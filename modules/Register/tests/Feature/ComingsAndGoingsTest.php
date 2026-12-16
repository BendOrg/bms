<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\MenuItem;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Reports\ComingsAndGoings;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    // What the tests start with is recorded long before the report's range, so only the moves under test show.
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00', 'Australia/Sydney'));
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
    $this->lot = Lot::factory()->create(['lot_no' => '7']);
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
    $this->owner = Contact::factory()->inGroup('residents')->create(['first_name' => 'Opal', 'last_name' => 'Owner']);
    LotOwner::factory()->create(['lot_id' => $this->lot->id, 'contact_id' => $this->owner->id, 'owned_from' => '2020-01-01']);
    $this->officer = Contact::factory()->inGroup('admin-team')->create(['first_name' => 'Ada', 'last_name' => 'Admin']);
});

function cgStay(Contact $person, string $role = 'tenant', array $over = []): Occupancy
{
    return Occupancy::factory()->create($over + ['household_id' => test()->household->id, 'contact_id' => $person->id, 'role' => $role, 'moved_in' => '2025-01-01']);
}

function cgRows(string $html): int
{
    return substr_count($html, 'data-movement');
}

it('lists moves by an officer, an owner and a resident', function () {
    $tenant = Contact::factory()->create(['first_name' => 'Terry', 'last_name' => 'Tenant']);
    $tenancy = cgStay($tenant);
    $resident = Contact::factory()->inGroup('residents')->create(['first_name' => 'Fay', 'last_name' => 'Family']);
    $home = cgStay($resident, 'family');

    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));

    $this->actingAs($this->officer)->post("/register/households/{$this->household->id}/move-in", [
        'contact_id' => '', 'first_name' => 'Nell', 'last_name' => 'Newcomer', 'email' => 'nell@example.test',
        'phone' => '0400 000 000', 'role' => 'tenant', 'moved_in' => '2027-01-10',
    ])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post("/my-lots/{$this->lot->id}/stays/{$tenancy->id}/move-out", ['moved_out' => '2027-01-18'])
        ->assertSessionHasNoErrors();
    $this->actingAs($resident)->post("/me/homes/{$home->id}/move-out", ['moved_out' => '2027-01-19'])
        ->assertSessionHasNoErrors();

    $html = $this->actingAs($this->officer)->get('/register/comings-and-goings')->assertOk()
        ->assertSeeInOrder(['Recorded', 'Lot', 'Household', 'Person', 'Role', 'Move', 'By'])
        // Newest first: the resident's move-out, the owner's, then the officer's move-in.
        ->assertSeeInOrder([
            'Fay Family', 'Family or partner', 'Moved out 19 Jan 2027', 'Fay Family', 'as resident',
            'Terry Tenant', 'Tenant', 'Moved out 18 Jan 2027', 'Opal Owner', 'as owner',
            'Nell Newcomer', 'Tenant', 'Moved in 10 Jan 2027', 'Ada Admin', 'as officer',
        ])
        ->assertSee('Lot 7')->assertSee('7a')->assertSee('20 Jan 2027')
        ->getContent();
    expect(cgRows($html))->toBe(3);

    $rows = app(ComingsAndGoings::class)->between(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-31'));
    expect(array_map(fn ($m) => [$m->stay->contact->name, $m->direction, $m->date->toDateString(), $m->by, $m->as], $rows))->toBe([
        ['Fay Family', 'out', '2027-01-19', 'Fay Family', 'resident'],
        ['Terry Tenant', 'out', '2027-01-18', 'Opal Owner', 'owner'],
        ['Nell Newcomer', 'in', '2027-01-10', 'Ada Admin', 'officer'],
    ]);
});

it('tells an owner\'s move-in from an officer\'s move-out of the same stay', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->actingAs($this->owner)->post("/my-lots/{$this->lot->id}/tenants", [
        'email' => 'brief@example.test', 'first_name' => 'Bri', 'last_name' => 'Brief', 'role' => 'tenant', 'moved_in' => '2027-01-05',
    ])->assertSessionHasNoErrors();
    $stay = Occupancy::query()->latest('id')->first();
    $this->actingAs($this->officer)->post("/register/occupancies/{$stay->id}/move-out", ['moved_out' => '2027-01-19'])->assertSessionHasNoErrors();

    $rows = app(ComingsAndGoings::class)->between(CarbonImmutable::parse('2027-01-20'), CarbonImmutable::parse('2027-01-20'));
    expect(array_map(fn ($m) => [$m->direction, $m->by, $m->as], $rows))->toBe([
        ['out', 'Ada Admin', 'officer'],
        ['in', 'Opal Owner', 'owner'],
    ]);
});

it('shows a stay a resident records and leaves themselves as by the resident', function () {
    $visitor = Contact::factory()->inGroup('residents')->create(['first_name' => 'Vic', 'last_name' => 'Visitor']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::set('bms-application', ['register.stay_max_months' => '6'], '2020-01-01');
    $this->actingAs($visitor)->post('/me/stays', ['household_id' => $this->household->id, 'role' => 'visitor', 'expected_until' => '2027-02-01'])
        ->assertSessionHasNoErrors();
    $stay = Occupancy::query()->where('contact_id', $visitor->id)->sole();
    $this->post("/me/stays/{$stay->id}/leave")->assertSessionHasNoErrors();

    $rows = app(ComingsAndGoings::class)->between(CarbonImmutable::parse('2027-01-20'), CarbonImmutable::parse('2027-01-20'));
    expect(array_map(fn ($m) => [$m->direction, $m->date->toDateString(), $m->by, $m->as], $rows))->toBe([
        ['out', '2027-01-20', 'Vic Visitor', 'resident'],
        ['in', '2027-01-20', 'Vic Visitor', 'resident'],
    ]);
    $html = $this->actingAs($this->officer)->get('/register/comings-and-goings')->assertOk()
        ->assertSeeInOrder(['Moved out 20 Jan 2027', 'Vic Visitor', 'as resident', 'Moved in 20 Jan 2027', 'Vic Visitor', 'as resident'])
        ->assertDontSee('as officer')->getContent();
    expect(cgRows($html))->toBe(2);
});

it('still shows an owner moving themselves out through the owner pages as the owner', function () {
    $own = cgStay($this->owner, 'owner');
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->actingAs($this->owner)->post("/my-lots/{$this->lot->id}/stays/{$own->id}/move-out", ['moved_out' => '2027-01-19'])
        ->assertSessionHasNoErrors();

    $rows = app(ComingsAndGoings::class)->between(CarbonImmutable::parse('2027-01-20'), CarbonImmutable::parse('2027-01-20'));
    expect(array_map(fn ($m) => [$m->direction, $m->by, $m->as], $rows))->toBe([['out', 'Opal Owner', 'owner']]);
});

it('lists a back-dated move by when it was recorded', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->actingAs($this->owner)->post("/my-lots/{$this->lot->id}/tenants", [
        'email' => 'late@example.test', 'first_name' => 'Lou', 'last_name' => 'Late', 'role' => 'tenant', 'moved_in' => '2026-10-01',
    ])->assertSessionHasNoErrors()->assertRedirect("/register/lots/{$this->lot->id}");

    $this->actingAs($this->officer);
    $this->get('/register/comings-and-goings')->assertOk()
        ->assertSee('value="2026-12-21"', false)->assertSee('value="2027-01-20"', false)
        ->assertSee('Lou Late')->assertSee('Moved in 1 Oct 2026')->assertSee('as owner');
    $this->get('/register/comings-and-goings?from=2026-10-01&to=2026-10-31')->assertOk()->assertDontSee('Lou Late');
});

it('strikes through a withdrawn move with its reason', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->actingAs($this->officer)->post("/register/households/{$this->household->id}/move-in", [
        'contact_id' => '', 'first_name' => 'Wes', 'last_name' => 'Wrong', 'email' => 'wes@example.test',
        'phone' => '0400 000 000', 'role' => 'tenant', 'moved_in' => '2027-01-10',
    ])->assertSessionHasNoErrors();
    $stay = Occupancy::query()->latest('id')->first();
    $this->post("/register/occupancies/{$stay->id}/withdraw", ['reason' => 'Wrong household'])->assertSessionHasNoErrors();

    $html = $this->get('/register/comings-and-goings')->assertOk()
        ->assertSee('Wes Wrong')->assertSee('Withdrawn: Wrong household')->getContent();
    expect(cgRows($html))->toBe(1)
        ->and(preg_match('/<tr[^>]*data-movement[^>]*line-through/', $html))->toBe(1);
});

it('shows seeded moves as recorded by BMS', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $past = cgStay(Contact::factory()->create(['first_name' => 'Pat', 'last_name' => 'Past']), 'tenant', ['moved_in' => '2020-01-01', 'moved_out' => '2021-01-01']);

    $rows = app(ComingsAndGoings::class)->between(CarbonImmutable::parse('2027-01-20'), CarbonImmutable::parse('2027-01-20'));
    expect(array_map(fn ($m) => [$m->stay->id, $m->direction, $m->date->toDateString(), $m->by, $m->as], $rows))->toBe([
        [$past->id, 'in', '2020-01-01', 'BMS', 'system'],
        [$past->id, 'out', '2021-01-01', 'BMS', 'system'],
    ]);

    $html = $this->actingAs($this->officer)->get('/register/comings-and-goings')->assertOk()
        ->assertSee('Moved in 1 Jan 2020')->assertSee('Moved out 1 Jan 2021')->assertSee('BMS')->getContent();
    expect(cgRows($html))->toBe(2);
});

it('needs view-register', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->actingAs(Contact::factory()->inGroup('residents')->create())->get('/register/comings-and-goings')->assertForbidden();
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/register/comings-and-goings')->assertOk();
});

it('links each name to the contact page', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $person = Contact::factory()->create(['first_name' => 'Lin', 'last_name' => 'Linked']);
    cgStay($person);

    $this->actingAs($this->officer)->get('/register/comings-and-goings')->assertOk()
        ->assertSee('href="/contacts/'.$person->id.'"', false);
});

it('has a print version', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->actingAs($this->officer)->get('/register/comings-and-goings?from=2027-01-01&to=2027-01-20')->assertOk()
        ->assertSee('data-print', false)->assertSee('print:hidden', false)
        ->assertSee('Bend Management System, printed 20 Jan 2027, 10:00 am')->assertSee('Recorded from 1 Jan 2027 to 20 Jan 2027.');
});

/** The Register fold-out of the page's menu bar, from its <details data-menu> to its </details>. */
function cgRegisterMenu(string $html): string
{
    expect(preg_match('~<details data-menu[^>]*>\s*<summary[^>]*>Register\b.*?</details>~s', $html, $menu))->toBe(1);

    return $menu[0];
}

it('puts Overview, NA Roll and the report under the Register menu', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $menu = cgRegisterMenu($this->actingAs($this->officer)->get('/register')->assertOk()->getContent());

    expect($menu)->toContain('href="/register"')
        ->and(strpos($menu, '>Overview<'))->toBeLessThan(strpos($menu, '>NA Roll<'))
        ->and(strpos($menu, '>NA Roll<'))->toBeLessThan(strpos($menu, '>Comings and goings<'))
        ->and($menu)->toContain('href="/register/roll"')->toContain('href="/register/comings-and-goings"');
});

it('offers NA Roll only to those who may see the roll', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $convenor = Contact::factory()->inGroup('convenors')->create();
    expect(Gate::forUser($convenor)->allows('view-register'))->toBeTrue()
        ->and(Gate::forUser($convenor)->allows('view-roll'))->toBeFalse();

    $menu = cgRegisterMenu($this->actingAs($convenor)->get('/register')->assertOk()->getContent());
    expect($menu)->toContain('>Overview<')->toContain('>Comings and goings<')->not->toContain('NA Roll');
});

it('lights the Register menu on every register page, and Overview on all but the report and the roll', function (string $page, string $current, string $group = 'admin-team') {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $stay = cgStay(Contact::factory()->create());
    $url = str_replace(['{lot}', '{household}', '{stay}'], [(string) $this->lot->id, (string) $this->household->id, (string) $stay->id], $page);
    $menu = cgRegisterMenu($this->actingAs(Contact::factory()->inGroup($group)->create())->get($url)->assertOk()->getContent());

    expect(preg_match('~<summary\s+data-current="true"[^>]*>Register~', $menu))->toBe(1);
    preg_match_all('~<a [^>]*aria-current="page"[^>]*>([^<]*)</a>~', $menu, $marked);
    expect($marked[1])->toBe([$current]);
})->with([
    'overview' => ['/register', 'Overview'],
    'a lot' => ['/register/lots/{lot}', 'Overview'],
    'a household' => ['/register/households/{household}/edit', 'Overview'],
    'a move-out' => ['/register/occupancies/{stay}/move-out', 'Overview'],
    'final accounts' => ['/register/final-accounts', 'Overview', 'finance-team'],
    'the roll' => ['/register/roll', 'NA Roll'],
    'the report' => ['/register/comings-and-goings', 'Comings and goings'],
]);

it('lets a menu item match several route names', function () {
    $item = new MenuItem('register', 'A', 'register.roll', pattern: ['register.roll', 'register.lots.*']);

    expect($item->matches('register.roll'))->toBeTrue()
        ->and($item->matches('register.lots.show'))->toBeTrue()
        ->and($item->matches('register.contacts.show'))->toBeFalse()
        ->and($item->matches(null))->toBeFalse()
        ->and((new MenuItem('register', 'B', 'register.roll'))->matches('register.roll'))->toBeTrue();
});

it('falls back to the last 30 days when a date is not understood, and says so', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));

    $this->actingAs($this->officer)->get('/register/comings-and-goings?from=2027-02-30&to=2027-01-20')->assertOk()
        ->assertSee('value="2026-12-21"', false)->assertSee('value="2027-01-20"', false)
        ->assertSee('A date was not understood, so this shows 21 Dec 2026 to 20 Jan 2027.');
    $this->get('/register/comings-and-goings?from=2027-01-01&to=soon')->assertOk()
        ->assertSee('value="2027-01-01"', false)->assertSee('value="2027-01-20"', false)
        ->assertSee('A date was not understood, so this shows 1 Jan 2027 to 20 Jan 2027.');
    $this->get('/register/comings-and-goings?from=2027-01-01&to=2027-01-20')->assertOk()->assertDontSee('not understood');
    $this->get('/register/comings-and-goings')->assertOk()->assertDontSee('not understood');
});

it('shows at most 366 days, ending on the To date, and says so', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));

    $this->actingAs($this->officer)->get('/register/comings-and-goings?from=2020-01-01&to=2027-01-20')->assertOk()
        ->assertSee('value="2026-01-20"', false)->assertSee('value="2027-01-20"', false)
        ->assertSee('A report covers at most 366 days, so this shows 20 Jan 2026 to 20 Jan 2027.');
    $this->get('/register/comings-and-goings?from=2026-01-20&to=2027-01-20')->assertOk()
        ->assertSee('value="2026-01-20"', false)->assertDontSee('at most 366 days');
});

it('adds no row for an update that is not a move', function () {
    $first = cgStay(Contact::factory()->create(['first_name' => 'Fran', 'last_name' => 'First']));
    $second = cgStay(Contact::factory()->create(['first_name' => 'Sid', 'last_name' => 'Second']), 'family');
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));

    // The bills tick passed on: updates whose after_values have no moved_out.
    $this->actingAs($this->officer)->post("/register/occupancies/{$second->id}/receives-bills")->assertSessionHasNoErrors();
    // A moving-out date taken back: an update whose moved_out is JSON null.
    $first->moved_out = '2027-01-19';
    $first->save();
    $first->moved_out = null;
    $first->save();

    // Both kinds of update are on the trail: one without the key, one with it set to JSON null.
    $updates = fn (Occupancy $stay) => AuditEntry::query()->where('subject_type', Occupancy::class)
        ->where('subject_id', $stay->id)->where('action', 'update')->get()->pluck('after_values');
    expect($updates($second)->contains(fn ($v) => ! array_key_exists('moved_out', $v ?? [])))->toBeTrue()
        ->and($updates($first)->contains(fn ($v) => array_key_exists('moved_out', $v ?? []) && $v['moved_out'] === null))->toBeTrue();

    $rows = app(ComingsAndGoings::class)->between(CarbonImmutable::parse('2027-01-20'), CarbonImmutable::parse('2027-01-20'));
    expect(array_map(fn ($m) => [$m->stay->contact->name, $m->direction, $m->date->toDateString()], $rows))->toBe([
        ['Fran First', 'out', '2027-01-19'],
    ]);
});
