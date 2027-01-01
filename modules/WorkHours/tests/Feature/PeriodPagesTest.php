<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\OrgDeal;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** A mover split over two lots, and a tenant alone on a lot whose owner is ticked to receive the invoice. */
function ppRegister(): void
{
    $lotA = Lot::factory()->create(['lot_no' => '1']);
    $lotB = Lot::factory()->create(['lot_no' => '2']);
    $lotC = Lot::factory()->create(['lot_no' => '3']);
    $hA = Household::factory()->create(['lot_id' => $lotA->id]);
    $hB = Household::factory()->create(['lot_id' => $lotB->id]);
    $hC = Household::factory()->create(['lot_id' => $lotC->id]);

    $mover = Contact::factory()->create(['first_name' => 'Mover', 'last_name' => 'Madeup']);
    $tenant = Contact::factory()->create(['first_name' => 'Tess', 'last_name' => 'Tenant']);
    $owner = Contact::factory()->create(['first_name' => 'Olive', 'last_name' => 'Owner']);
    $spare = Contact::factory()->create(['first_name' => 'Sam', 'last_name' => 'Spare']);

    Occupancy::factory()->create(['contact_id' => $mover->id, 'household_id' => $hA->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2027-03-01']);
    Occupancy::factory()->create(['contact_id' => $mover->id, 'household_id' => $hB->id, 'role' => 'tenant', 'moved_in' => '2027-03-01']);
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => $hC->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    LotOwner::factory()->create(['lot_id' => $lotA->id, 'contact_id' => $spare->id, 'owned_from' => '2010-01-01']);
    LotOwner::factory()->create(['lot_id' => $lotB->id, 'contact_id' => $spare->id, 'owned_from' => '2010-01-01']);
    LotOwner::factory()->create(['lot_id' => $lotC->id, 'contact_id' => $owner->id, 'owned_from' => '2010-01-01']);
}

function ppUser(string $level): Contact
{
    return Contact::factory()->inGroup($level)->create();
}

it('shows the Bookkeeper the overview with the mover on both lots', function () {
    ppRegister();

    $this->actingAs(ppUser('bookkeepers'))->get('/work-hours/periods/2027-01-01')
        ->assertOk()
        ->assertSeeInOrder(['Lot 1', 'Mover Madeup', 'Lot 2', 'Mover Madeup', 'Lot 3', 'Tess Tenant'])
        ->assertSee('Olive Owner')
        ->assertSee('Jan 2027')
        ->assertSee('/work-hours/periods/2027-01-01/shortfall', false);
});

it('redirects the periods index to the current period', function () {
    $this->actingAs(ppUser('finance-team'))->get('/work-hours/periods')
        ->assertRedirect('/work-hours/periods/2027-01-01');
});

it('lets the Auditor read both pages', function () {
    ppRegister();
    $auditor = ppUser('auditors');

    $this->actingAs($auditor)->get('/work-hours/periods/2027-01-01')->assertOk();
    $this->actingAs($auditor)->get('/work-hours/periods/2027-01-01/shortfall')->assertOk();
});

it('keeps everyone else out', function (string $level) {
    foreach (['/work-hours/periods', '/work-hours/periods/2027-01-01', '/work-hours/periods/2027-01-01/shortfall'] as $url) {
        $this->actingAs(ppUser($level))->get($url)->assertForbidden();
    }
})->with(['residents', 'convenors']);

it('lists the ticked owner as the payer with the amount on the shortfall list', function () {
    ppRegister();

    $this->actingAs(ppUser('bookkeepers'))->get('/work-hours/periods/2027-01-01/shortfall')
        ->assertOk()
        ->assertSee('Olive Owner')
        ->assertSee('$500.00')
        // The tenant is not the payer; the description says whose hours the owner pays for.
        ->assertSee('work hours short, Jan 2027 – Jun 2027: Tess Tenant 20 h');
});

it('hides amounts and the shortfall link when billing is off', function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'no'], '2027-01-01');
    ppRegister();
    $user = ppUser('bookkeepers');

    $this->actingAs($user)->get('/work-hours/periods/2027-01-01')
        ->assertOk()
        ->assertSee('Billing is switched off')
        ->assertDontSee('$')
        ->assertDontSee('/shortfall', false);

    $this->actingAs($user)->get('/work-hours/periods/2027-01-01/shortfall')
        ->assertOk()
        ->assertSee('Billing is switched off')
        ->assertDontSee('$');
});

it('gives 404 for a start that is not a period', function (string $start) {
    $user = ppUser('bookkeepers');

    $this->actingAs($user)->get("/work-hours/periods/{$start}")->assertNotFound();
    $this->actingAs($user)->get("/work-hours/periods/{$start}/shortfall")->assertNotFound();
})->with(['nonsense', '2027-02-01', '2027-13-01', '2027-1-1']);

it('has no csv link and escapes names', function () {
    ppRegister();
    Contact::query()->where('first_name', 'Olive')->first()->update(['first_name' => '<b>Olive</b>']);
    $user = ppUser('finance-team');

    foreach (['/work-hours/periods/2027-01-01', '/work-hours/periods/2027-01-01/shortfall'] as $url) {
        $this->actingAs($user)->get($url)->assertOk()->assertDontSee('csv', false)->assertDontSee('CSV', false);
    }
    $this->actingAs($user)->get('/work-hours/periods/2027-01-01/shortfall')->assertDontSee('<b>Olive</b>', false)->assertSee('&lt;b&gt;Olive&lt;/b&gt;', false);
});

it('shows the currency each billed owner pays in on the overview and the shortfall list', function () {
    ppRegister();
    $olive = LotOwner::query()->whereHas('contact', fn ($q) => $q->where('first_name', 'Olive'))->sole();
    CurrencyChoice::factory()->create(['lot_owner_id' => $olive->id, 'currency' => 'alternative', 'effective_from' => '2026-01-01']);
    $bookkeeper = ppUser('bookkeepers');

    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01')->assertOk()
        ->assertSeeInOrder(['Olive Owner', 'pays in Sapphs'])
        ->assertSeeText('pays in not recorded');
    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01/shortfall')->assertOk()
        ->assertSeeInOrder(['Pays in', 'Olive Owner', 'Lot 3', 'Sapphs']);
});

it('reads the period\'s entries once for the overview (#208)', function () {
    ppRegister();
    $treasurer = ppUser('finance-team');
    $this->actingAs($treasurer)->get('/work-hours/periods/2027-01-01')->assertOk();

    $reads = 0;
    DB::listen(function ($query) use (&$reads) {
        if (str_starts_with(strtolower($query->sql), 'select * from `wh_entries`')) {
            $reads++;
        }
    });
    $this->get('/work-hours/periods/2027-01-01')->assertOk();

    expect($reads)->toBe(1);
});

it('shows why somebody is exempt only to those who may see exemptions (#440)', function () {
    ppRegister();
    Exemption::factory()->create(['contact_id' => Contact::query()->where('first_name', 'Tess')->sole()->id,
        'from_date' => '2026-01-01', 'to_date' => null, 'share' => 1, 'decision_ref' => 'Made-up private reason']);

    $this->actingAs(ppUser('bookkeepers'))->get('/work-hours/periods/2027-01-01')->assertOk()
        ->assertSee('Exempt')->assertDontSee('Made-up private reason');
    $this->actingAs(ppUser('finance-team'))->get('/work-hours/periods/2027-01-01')->assertOk()
        ->assertSee('Exempt (Made-up private reason)');
});

/** A private lot with two households: 7 h over in one, 19.5 h short in the other (the rules ask 24 h of each adult). */
function ppTwoHouseholds(bool $organisation = false): Lot
{
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes', 'wh.hours_per_period' => '24'] + ($organisation ? ['wh.org_billing' => 'all_hours'] : []), '2026-07-01');
    $lot = Lot::factory()->create(['lot_no' => '11']);
    $owner = $organisation ? Contact::factory()->organisation()->create() : Contact::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2010-01-01']);
    if ($organisation) {
        OrgDeal::factory()->create(['contact_id' => $owner->id, 'from_date' => '2026-07-01']);
    }
    foreach (['11B' => ['Una' => 2.5, 'Vic' => 26], '11A' => ['Wim' => 0, 'Xan' => 55]] as $label => $people) {
        $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => $label]);
        foreach ($people as $name => $hours) {
            $person = Contact::factory()->create(['first_name' => $name, 'last_name' => 'Madeup']);
            Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
            foreach ($hours > 0 ? array_filter([min($hours, 15), min(max($hours - 15, 0), 15), min(max($hours - 30, 0), 15), max($hours - 45, 0)]) : [] as $day => $part) {
                Entry::factory()->create(['worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'work_date' => '2027-01-0'.($day + 1), 'hours' => $part]);
            }
        }
    }

    return $lot;
}

it('groups a lot with several households by household, with what each is missing or over (#450)', function () {
    ppTwoHouseholds();

    $this->actingAs(ppUser('finance-team'))->get('/work-hours/periods/2027-01-01')->assertOk()
        ->assertSeeTextInOrder(['Lot 11', 'Household 11A', '55 of 48 h', '7 h over', 'Wim Madeup', 'Xan Madeup', 'Household 11B', '28.5 of 48 h', '19.5 h missing', 'Una Madeup', 'Vic Madeup',
            'Each household counts on its own: hours over in one do not help another.', '96', '83.5', '19.5', '$487.50']);
});

it('gives an organisation\'s households their hours only, since the organisation pays for them all (#450)', function () {
    ppTwoHouseholds(organisation: true);

    $this->actingAs(ppUser('finance-team'))->get('/work-hours/periods/2027-01-01')->assertOk()
        ->assertSeeTextInOrder(['Household 11A', '55 of 48 h', 'Household 11B', '28.5 of 48 h'])
        ->assertDontSeeText('h missing')->assertDontSeeText('7 h over')->assertDontSeeText('Each household counts on its own');
});

it('names no household on a lot with one (#450)', function () {
    ppRegister();

    $this->actingAs(ppUser('finance-team'))->get('/work-hours/periods/2027-01-01')->assertOk()->assertDontSeeText('Household ');
});
