<?php

use Carbon\CarbonImmutable;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Privacy\Removals;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Contacts\Connection;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Group;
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
use Tests\Support\PolicyFixture;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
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
    $owner = Contact::factory()->create(['first_name' => 'Olive', 'last_name' => 'Owner']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2010-01-01']);
    $tenant = Contact::factory()->create(['first_name' => 'Tamsin', 'last_name' => 'Quuxley']);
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
    $child = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $child->id, 'household_id' => $home->id, 'role' => 'family', 'moved_in' => '2015-01-01', 'moved_out' => '2026-06-01']);
    $carer = Contact::factory()->create();
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $carer->id, 'from' => '2015-01-01', 'to' => '2026-06-01']);
    $today = CarbonImmutable::today('Australia/Sydney');
    $before = Connection::endedOn($carer, $today, app(PolicySettings::class));
    expect($before?->toDateString())->toBe('2026-05-31');

    rphRemove($child);

    expect($child->fresh()->isRemoved())->toBeTrue()
        ->and(Connection::endedOn($carer, $today, app(PolicySettings::class))?->toDateString())->toBe('2026-05-31')
        ->and(Connection::never($carer, CarbonImmutable::now(), app(PolicySettings::class)))->toBeFalse();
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

/** A family member who received a household's bills, confirmed for removal by two made-up officers. */
function rphConfirmedResident(string $movedOut): array
{
    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Fenella', 'last_name' => 'Quuxwick']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2020-01-01', 'moved_out' => $movedOut, 'receives_bills' => true]);
    $removals = app(Removals::class);
    $request = $removals->ask($person, Contact::factory()->inGroup('admin-team')->create(), 'email');
    $removals->prepare($request, Contact::factory()->inGroup('admin-team')->create());
    $confirmer = Contact::factory()->inGroup('admin-team')->create();
    test()->actingAs($confirmer);
    $removals->confirm($request, $confirmer);

    return [$person, $request->fresh()];
}

function rphSettle(RemovalRequest $request): Contact
{
    $finance = Contact::factory()->inGroup('finance-team')->create();
    test()->actingAs($finance);
    app(Removals::class)->billsSettled($request, $finance, 'Paid, see MYOB');

    return $finance;
}

it('asks Finance Team again when a period the person was in closes after the statement', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Australia/Sydney'));
    app(PeriodCalendar::class)->fromKey('2026-07-01');
    [$person, $request] = rphConfirmedResident('2026-12-01');
    $finance = rphSettle($request);

    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('waiting');

    // The period has closed: the statement came before it, so it no longer counts.
    $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00', 'Australia/Sydney'));
    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('waiting');
    $this->actingAs($finance)->get('/removals')->assertOk()
        ->assertSee('before the last bill was closed')
        ->assertSee("/removals/{$request->id}/bills-settled", false);

    rphSettle($request->fresh());
    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('done')->and($person->fresh()->isRemoved())->toBeTrue();
});

it('asks Finance Team again when a final account is done after the statement', function () {
    [$person, $request] = rphConfirmedResident('2026-06-01');
    $account = FinalAccount::forceCreate(['occupancy_id' => Occupancy::query()->where('contact_id', $person->id)->value('id'), 'raised_on' => '2026-06-02']);
    rphSettle($request);
    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('waiting');

    $this->travel(1)->hours();
    $account->done_on = '2027-01-20';
    $account->save();
    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('waiting');

    $this->travel(1)->hours();
    rphSettle($request->fresh());
    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('done');
});

it('lists no blocker for someone who only signed, did hours and left', function () {
    $person = Contact::factory()->withoutLogin()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2026-06-30']);
    Entry::factory()->create(['worker_contact_id' => $person->id]);
    Group::factory()->create();

    expect(app(PersonalDataRegistry::class)->blockers($person))->toBe([]);
});
