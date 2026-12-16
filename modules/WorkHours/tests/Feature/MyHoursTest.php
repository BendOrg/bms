<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\tests\Feature\RulesFixture;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    RulesFixture::save(['wh.hours_per_period' => '24']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: Contact, 1: Contact} */
function mhTenant(array $person = [], string $since = '2020-01-01'): array
{
    $user = Contact::factory()->inGroup('residents')->create($person + ['details_confirmed_at' => now()]);
    $record = $user;
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    Occupancy::factory()->create(['contact_id' => $record->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => $since]);

    return [$user, $record];
}

function mhEntry(Contact $credit, float $hours, array $attributes = [], ?Task $task = null): Entry
{
    return Entry::factory()->create($attributes + [
        'worker_contact_id' => $credit->id, 'credit_contact_id' => $credit->id,
        'task_id' => ($task ?? Task::factory()->approved()->create())->id,
        'work_date' => '2027-01-12', 'hours' => $hours,
    ]);
}

it('shows done of owed with the hours left', function () {
    [$user, $person] = mhTenant();
    mhEntry($person, 6);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('6 of 24')
        ->assertSee('18 hours to go');
});

it('explains a part-period figure in the notes', function () {
    [$user] = mhTenant([], '2027-03-01');

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('Part of the period (122 days)');
});

it('lists entries credited to the person by someone else, and not another neighbour\'s', function () {
    [$user, $person] = mhTenant();
    [, $other] = mhTenant();
    $typist = Contact::factory()->create(['first_name' => 'Tina', 'last_name' => 'Typist']);
    mhEntry($person, 3, ['worker_contact_id' => $other->id, 'entered_by' => $typist->id, 'note' => 'Helped with the mulch']);
    mhEntry($other, 4, ['note' => 'Neighbour only note']);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('Helped with the mulch')
        ->assertSee('recorded by Tina Typist')
        ->assertDontSee('Neighbour only note')
        ->assertSee('3 of 24');
});

it('shows who an entry is for when the person worked for someone else', function () {
    [$user, $person] = mhTenant();
    [, $other] = mhTenant(['first_name' => 'Zelda', 'last_name' => 'Madeup']);
    mhEntry($other, 2, ['worker_contact_id' => $person->id, 'entered_by' => $user->id]);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('for Zelda Madeup')
        ->assertDontSee('recorded by');
});

it('strikes a withdrawn entry through with its reason and does not count it', function () {
    [$user, $person] = mhTenant();
    mhEntry($person, 5);
    mhEntry($person, 7, ['note' => 'Typed twice'])->withdraw('Entered twice');

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('5 of 24')
        ->assertSee('Entered twice')
        ->assertSee('line-through', false);
});

it('marks an entry on a declined task with the convenor\'s note and does not count it', function () {
    [$user, $person] = mhTenant();
    $task = Task::factory()->declined()->create(['note' => 'Not a group job']);
    mhEntry($person, 2, [], $task);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('0 of 24')
        ->assertSee('Task declined')
        ->assertSee('Not a group job');
});

it('escapes text from entries', function () {
    [$user, $person] = mhTenant();
    mhEntry($person, 1, ['note' => '<script>alert(1)</script>']);

    $this->actingAs($user)->get('/work-hours')
        ->assertDontSee('<script>alert(1)</script>', false);
});

it('shows an earlier period and refuses a date that starts no period', function () {
    [$user, $person] = mhTenant();
    mhEntry($person, 4, ['work_date' => '2026-09-01']);

    $this->actingAs($user)->get('/work-hours?period=2026-07-01')
        ->assertOk()
        ->assertSee('4 of 24');
    $this->actingAs($user)->get('/work-hours?period=2026-08-01')->assertNotFound();
    $this->actingAs($user)->get('/work-hours?period=nonsense')->assertNotFound();
});

it('points to the job board when hours are left and jobs are open', function () {
    [$user] = mhTenant();
    BoardJob::factory()->create(['est_hours' => 2]);
    BoardJob::factory()->create(['est_hours' => 1.5]);
    BoardJob::factory()->create(['state' => 'taken', 'est_hours' => 9]);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('2 jobs on the job board, about 3.5 hours. Have a look if any suit you.');
});

it('does not point to the job board when nothing is left', function () {
    [$user, $person] = mhTenant();
    BoardJob::factory()->create(['est_hours' => 2]);

    mhEntry($person, 24);
    $this->actingAs($user)->get('/work-hours')->assertOk()->assertDontSee('job board');
});

it('stops with a 503 naming the setting when hours per period is missing', function () {
    $inForce = PolicyVersion::inForce(app(PolicyRegistry::class)->row('work-contributions'), '2020-01-01');
    PolicyFixture::accept('work-contributions', array_diff_key($inForce->values(), ['wh.hours_per_period' => 1]), '2020-01-01');
    [$user] = mhTenant();

    $this->actingAs($user)->get('/work-hours')
        ->assertStatus(503)
        ->assertSee('wh.hours_per_period');
});

it('needs a log-in', function () {
    $this->get('/work-hours')->assertRedirect();
});

/** Lot 19 with two households: Front (the owner Olive, and tenant Tess) and Back (tenant Bram). */
function mhHouseholds(?string $ownedTo = null): array
{
    $lot = Lot::factory()->create(['lot_no' => '19']);
    $front = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Front']);
    $back = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Back']);
    $make = fn (string $first, Household $household, string $role) => tap(
        Contact::factory()->inGroup('residents')->create(['first_name' => $first, 'last_name' => 'Madeup', 'details_confirmed_at' => now()]),
        fn ($c) => Occupancy::factory()->create(['contact_id' => $c->id, 'household_id' => $household->id, 'role' => $role, 'moved_in' => '2020-01-01']),
    );
    $olive = $make('Olive', $front, 'owner');
    $tess = $make('Tess', $front, 'tenant');
    $bram = $make('Bram', $back, 'tenant');
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $olive->id, 'owned_from' => '2015-01-01', 'owned_to' => $ownedTo]);
    mhEntry($olive, 10);
    mhEntry($tess, 5);

    return [$olive, $tess, $bram];
}

it('lists the households an owner owns, with people in their own and totals for the other', function () {
    [$olive] = mhHouseholds();

    $this->actingAs($olive)->get('/work-hours')
        ->assertOk()
        ->assertSeeInOrder(['Households', 'Back', 'Lot 19', '24 h', '0 h', '24 h', 'Front', 'Lot 19', '48 h', '15 h', '33 h', 'Olive Madeup', '24 h', '10 h', '14 h', 'Tess Madeup', '24 h', '5 h', '19 h'])
        ->assertDontSee('Bram Madeup');
});

it('shows a resident only their own household, with its people', function () {
    [, $tess] = mhHouseholds();

    $response = $this->actingAs($tess)->get('/work-hours')
        ->assertOk()
        ->assertSee('Households')
        ->assertSee('Front')
        ->assertSee('Olive Madeup')
        ->assertDontSee('Bram Madeup');
    // One household row, so one "(Lot N)" tag; the Back household is not listed.
    expect(substr_count($response->getContent(), '(Lot '))->toBe(1);
});

it('shows an earlier period with that period figures', function () {
    [$olive] = mhHouseholds();
    mhEntry($olive, 7, ['work_date' => '2026-08-10']);

    $this->actingAs($olive)->get('/work-hours?period=2026-07-01')
        ->assertOk()
        ->assertSeeInOrder(['Households', 'Front', '48 h', '7 h', '41 h', 'Olive Madeup', '24 h', '7 h', '17 h']);
});

it('shows a former owner the sold lot in the period they owned it and not after', function () {
    [$olive] = mhHouseholds('2026-09-30');
    // Straight to the tables: audited models refuse bulk writes and deletes (#169).
    DB::table((new Occupancy)->getTable())->where('contact_id', $olive->id)->delete();
    $viewer = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    DB::table((new LotOwner)->getTable())->where('contact_id', $olive->id)->update(['contact_id' => $viewer->id]);

    $this->actingAs($viewer)->get('/work-hours?period=2026-07-01')
        ->assertOk()->assertSee('Households')->assertSee('Lot 19');
    $this->actingAs($viewer)->get('/work-hours')
        ->assertOk()->assertDontSee('Households')->assertDontSee('Lot 19');
});

it('gives a leaving user no households section', function () {
    [$olive] = mhHouseholds();
    $olive->login = LoginKind::LeavingUser;
    $olive->save();

    $this->actingAs($olive)->get('/work-hours')->assertOk()->assertDontSee('Households');
});

it('shows no households when a carer views someone they look after', function () {
    [$olive, $tess] = mhHouseholds();
    CarerLink::factory()->create(['contact_id' => $tess->id, 'carer_contact_id' => $olive->id, 'from' => '2020-01-01']);

    $this->actingAs($olive)->get('/work-hours?person='.$tess->id)->assertOk()->assertDontSee('Households');
});

it('gives a reader of the reports only their own households on My hours', function () {
    [$olive] = mhHouseholds();
    $reader = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);
    expect(Gate::forUser($reader)->allows('view-wh-reports'))->toBeTrue();

    // Owns and lives in nothing: no section, though the reports show everything.
    $this->actingAs($reader)->get('/work-hours')->assertOk()->assertDontSee('Households');

    // Owns one lot: only that lot's households.
    $other = Lot::factory()->create(['lot_no' => '77']);
    Household::factory()->create(['lot_id' => $other->id, 'label' => 'Elsewhere']);
    $mine = Lot::factory()->create(['lot_no' => '88']);
    Household::factory()->create(['lot_id' => $mine->id, 'label' => 'Mine']);
    LotOwner::factory()->create(['lot_id' => $mine->id, 'contact_id' => $reader->id, 'owned_from' => '2015-01-01']);

    $this->actingAs($reader)->get('/work-hours')->assertOk()
        ->assertSee('Lot 88')
        ->assertDontSee('Elsewhere')
        ->assertDontSee('Lot 19');
});

it('shows an owner the vacant share of their lot', function () {
    $owner = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    $lot = Lot::factory()->create(['lot_no' => '23']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2015-01-01']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Main']);
    Occupancy::factory()->create(['contact_id' => Contact::factory()->create()->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2027-04-01']);

    // Empty 1 January to 31 March: 90 of 181 days of 10 h.
    $this->actingAs($owner)->get('/work-hours')->assertOk()
        ->assertSeeInOrder(['Households', 'Main', 'Lot 23', 'Vacant lot share', 'Lot 23', '4.97 h', '0 h', '4.97 h']);
});

it('reads the period facts once', function () {
    [$olive] = mhHouseholds();

    DB::enableQueryLog();
    $this->actingAs($olive)->get('/work-hours')->assertOk()->assertSee('Households');
    $reads = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'from `wh_exemptions`'))->count();

    expect($reads)->toBe(1);
});
