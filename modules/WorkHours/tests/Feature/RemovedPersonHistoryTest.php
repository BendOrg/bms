<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\Removals;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Contacts\Connection;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\tests\Feature\RulesFixture;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    RulesFixture::save(['wh.billing_on' => 'yes']);
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
});

/** @return array{owed: float, done: float, short: float, amount: float} */
function rphTotals(string $start): array
{
    $calendar = app(PeriodCalendar::class);
    $period = $calendar->fromKey($start);
    $rules = WorkHoursRules::forPeriod($period, app(PolicySettings::class));

    return (new ObligationCalculator($rules))->overview(app(PeriodFactsReader::class)->read($period, $calendar))->totals();
}

/** Carries a removal through to the end, as two made-up officers and Finance Team. */
function rphRemove(Contact $person): void
{
    $removals = app(Removals::class);
    $request = $removals->ask($person, $person, 'on_page');
    $removals->prepare($request, Contact::factory()->inGroup('admin-team')->create());
    $confirmer = Contact::factory()->inGroup('admin-team')->create();
    test()->actingAs($confirmer);
    $removals->confirm($request, $confirmer);
    $removals->finishRest($request->fresh());
}

it('keeps a removed tenant in past periods, with the same totals', function () {
    $lot = Lot::factory()->create(['lot_no' => '1']);
    $home = Household::factory()->create(['lot_id' => $lot->id]);
    $owner = Contact::factory()->create(['first_name' => 'Olive', 'last_name' => 'Owner', 'birth_date' => '1960-01-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2010-01-01']);
    $tenant = Contact::factory()->create(['first_name' => 'Tamsin', 'last_name' => 'Quuxley', 'birth_date' => '1980-01-01']);
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => $home->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2026-12-01']);
    Entry::factory()->create(['task_id' => Task::factory()->create()->id, 'worker_contact_id' => $tenant->id, 'credit_contact_id' => $tenant->id, 'hours' => 6, 'work_date' => '2026-10-10']);

    $before = rphTotals('2026-07-01');
    expect($before['owed'])->toBeGreaterThan(0.0)->and($before['done'])->toBe(6.0);

    rphRemove($tenant);
    expect($tenant->fresh()->isRemoved())->toBeTrue();

    expect(rphTotals('2026-07-01'))->toBe($before);
    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create())->get('/work-hours/periods/2026-07-01')
        ->assertOk()
        ->assertSeeInOrder(['Lot 1', "Removed person {$tenant->id}"])
        ->assertDontSee('Quuxley');
});

it('keeps an ended care of a removed person in the carer\'s connection', function () {
    $home = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    $child = Contact::factory()->create(['birth_date' => '2010-01-01']);
    Occupancy::factory()->create(['contact_id' => $child->id, 'household_id' => $home->id, 'role' => 'family', 'moved_in' => '2015-01-01', 'moved_out' => '2026-06-01']);
    $carer = Contact::factory()->create();
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $carer->id, 'from' => '2015-01-01', 'to' => '2026-06-01']);
    $today = CarbonImmutable::today('Australia/Sydney');
    $before = Connection::endedOn($carer, $today);
    expect($before?->toDateString())->toBe('2026-05-31');

    rphRemove($child);

    expect($child->fresh()->isRemoved())->toBeTrue()
        ->and(Connection::endedOn($carer, $today)?->toDateString())->toBe('2026-05-31')
        ->and(Connection::never($carer))->toBeFalse();
});

it('keeps a removed organisation an organisation in past periods', function () {
    $lot = Lot::factory()->create(['lot_no' => '4']);
    $org = Contact::factory()->create(['organisation_name' => 'Made-up Holdings', 'first_name' => 'Ivo', 'last_name' => 'Quuxford', 'login' => LoginKind::None]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id, 'owned_from' => '2010-01-01', 'owned_to' => '2026-12-01']);
    $before = rphTotals('2026-07-01');

    rphRemove($org);

    $org->refresh();
    expect($org->isRemoved())->toBeTrue()
        ->and($org->isOrganisation())->toBeTrue()
        ->and($org->name)->toBe("Removed person {$org->id}")
        ->and($org->organisation_name)->not->toContain('Made-up')
        ->and(rphTotals('2026-07-01'))->toBe($before);
});
