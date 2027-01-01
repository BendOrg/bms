<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Entries\CarryOver;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Tests\Support\GroupsFixture;
use Tests\Support\RecordForm;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: Contact, 1: Contact} */
function coResident(string $first): array
{
    $user = Contact::factory()->inGroup('residents')->create(['first_name' => $first, 'last_name' => 'Madeup']);
    $person = $user;

    return [$user, $person];
}

/** A person who owns a lot nobody lives on. */
function coVacantOwner(): array
{
    [$user, $person] = coResident('Absentowner');
    $lot = Lot::factory()->create(['lot_no' => '71']);
    Household::factory()->create(['lot_id' => $lot->id]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2015-01-01']);

    return [$user, $person, $lot];
}

/** A person who rents a lot owned by someone else. */
function coTenant(): array
{
    [$user, $person] = coResident('Tenant');
    $lot = Lot::factory()->create(['lot_no' => '72']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => null]);

    return [$user, $person, $lot];
}

function coPeriod(string $date = '2027-01-20')
{
    return app(PeriodCalendar::class)->containing($date);
}

function coInput(Task $task, array $overrides = []): array
{
    return array_merge(['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '2.5', 'note' => 'Made-up carry'], $overrides);
}

function coDone(string $date, int $personId): float
{
    $calendar = app(PeriodCalendar::class);

    return app(PeriodFactsReader::class)->read($calendar->containing($date), $calendar)->hoursDone[$personId] ?? 0.0;
}

it('lists the previous, worked and next period as the choices', function () {
    $choices = app(CarryOver::class)->choices(coPeriod());

    expect(array_map(fn ($p) => $p->key(), $choices))->toBe(['2026-07-01', '2027-01-01', '2027-07-01']);
});

it('lets the owner of a vacant lot who lives elsewhere count hours in the next period', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'vacant_nonresident'], '2026-06-01');
    [$user, $person] = coVacantOwner();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $person, '2020-01-01');

    $this->actingAs($user)->get('/work-hours/record')->assertOk()
        ->assertSee('Count these hours in')->assertSee('Jul 2027 – Dec 2027')->assertSee('Jul 2026 – Dec 2026');

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(coInput($task, ['count_in_period' => '2027-07-01'])))->assertSessionHasNoErrors();

    $entry = Entry::query()->sole();
    expect($entry->count_in_period->toDateString())->toBe('2027-07-01')
        ->and($entry->work_date->toDateString())->toBe('2027-01-15')
        ->and(coDone('2027-01-20', $person->id))->toBe(0.0)
        ->and(coDone('2027-08-01', $person->id))->toBe(2.5);

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(coInput($task, ['hours' => '1', 'work_date' => '2027-01-14'])))->assertSessionHasNoErrors();
    expect(coDone('2027-01-20', $person->id))->toBe(1.0);
});

it('refuses a period that is not the previous, this or the next', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'vacant_nonresident'], '2026-06-01');
    [$user] = coVacantOwner();
    $task = Task::factory()->approved()->create();

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(coInput($task, ['count_in_period' => '2028-01-01'])))->assertSessionHasErrors('lines.0.count_in_period');
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(coInput($task, ['count_in_period' => 'nonsense'])))->assertSessionHasErrors('lines.0.count_in_period');

    expect(Entry::query()->count())->toBe(0);
});

it('does not offer a tenant the choice and refuses a forged value', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'vacant_nonresident'], '2026-06-01');
    [$user] = coTenant();
    $task = Task::factory()->approved()->create();

    $this->actingAs($user)->get('/work-hours/record')->assertOk()->assertDontSee('Count these hours in');
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(coInput($task, ['count_in_period' => '2027-07-01'])))->assertSessionHasErrors('lines.0.count_in_period');

    expect(Entry::query()->count())->toBe(0);
});

it('does not allow an owner who also stays on the lot, or an organisation owner', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'vacant_nonresident'], '2026-06-01');
    [, $stayer, $lot] = coVacantOwner();
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['contact_id' => $stayer->id, 'household_id' => $household->id, 'role' => 'visitor', 'moved_in' => '2027-03-01', 'moved_out' => '2027-03-05']);
    $carryOver = app(CarryOver::class);

    $organisationLot = Lot::factory()->create(['lot_no' => '73']);
    LotOwner::factory()->create(['lot_id' => $organisationLot->id, 'contact_id' => Contact::factory()->organisation()->create()->id, 'owned_from' => '2015-01-01']);
    $member = Contact::factory()->create();

    expect($carryOver->allowed($stayer->id, coPeriod()))->toBeFalse()
        ->and($carryOver->allowed($member->id, coPeriod()))->toBeFalse();
});

it('does not allow an owner whose lot is lived in all period', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'vacant_nonresident'], '2026-06-01');
    [, $person, $lot] = coVacantOwner();
    $other = Contact::factory()->create();
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['contact_id' => $other->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => null]);

    expect(app(CarryOver::class)->allowed($person->id, coPeriod()))->toBeFalse();
});

it('follows the calculator\'s owner rule: a seller and a buyer each qualify for their own vacant days (#209)', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'vacant_nonresident'], '2026-06-01');
    [, $seller, $lot] = coVacantOwner();
    LotOwner::query()->where('contact_id', $seller->id)->sole()->forceFill(['owned_to' => '2027-03-01'])->save();
    [, $buyer] = coResident('Buyer');
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $buyer->id, 'owned_from' => '2027-03-01']);
    $carryOver = app(CarryOver::class);

    expect($carryOver->allowed($seller->id, coPeriod()))->toBeTrue()
        ->and($carryOver->allowed($buyer->id, coPeriod()))->toBeTrue();
});

it('does not count a buyer whose days of ownership are all lived in (#209)', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'vacant_nonresident'], '2026-06-01');
    [, $seller, $lot] = coVacantOwner();
    LotOwner::query()->where('contact_id', $seller->id)->sole()->forceFill(['owned_to' => '2027-03-14'])->save();
    [, $buyer] = coResident('Buyer');
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $buyer->id, 'owned_from' => '2027-03-15']);
    [, $tenant] = coResident('Tenant');
    $household = Household::query()->where('lot_id', $lot->id)->sole();
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2027-03-01', 'moved_out' => null]);
    $carryOver = app(CarryOver::class);

    expect($carryOver->allowed($seller->id, coPeriod()))->toBeTrue()
        ->and($carryOver->allowed($buyer->id, coPeriod()))->toBeFalse();
});

it('follows wh.vacant_lot_owners_owing: with one, only the owner who receives the invoice (#209)', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'vacant_nonresident', 'wh.vacant_lot_owners_owing' => 'one'], '2026-06-01');
    [, $owner, $lot] = coVacantOwner();
    [, $partner] = coResident('Partner');
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $partner->id, 'owned_from' => '2016-01-01', 'receives_invoice' => false]);
    $carryOver = app(CarryOver::class);

    expect($carryOver->allowed($owner->id, coPeriod()))->toBeTrue()
        ->and($carryOver->allowed($partner->id, coPeriod()))->toBeFalse();
});

it('lets nobody choose when the setting says none', function () {
    [, $tenant] = coTenant();
    [, $owner] = coVacantOwner();

    expect(app(CarryOver::class)->allowed($tenant->id, coPeriod()))->toBeFalse()
        ->and(app(CarryOver::class)->allowed($owner->id, coPeriod()))->toBeFalse();
});

it('lets everyone choose when the setting says everyone', function () {
    [$tenantUser, $tenant] = coTenant();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $tenant, '2020-01-01');
    // Before any period is minted: a minted period keeps the version it was minted with.
    WorkHoursRulesFixture::save(['wh.carry_over' => 'everyone'], '2026-06-01');

    expect(app(CarryOver::class)->allowed($tenant->id, coPeriod()))->toBeTrue();

    $this->actingAs($tenantUser)->get('/work-hours/record')->assertSee('Count these hours in');
    $this->actingAs($tenantUser)->post('/work-hours/record', RecordForm::line(coInput($task, ['count_in_period' => '2026-07-01'])))->assertSessionHasNoErrors();

    expect(Entry::query()->sole()->count_in_period->toDateString())->toBe('2026-07-01')
        ->and(coDone('2026-08-01', $tenant->id))->toBe(2.5);
});

it('refuses the choice for everyone when the setting says none', function () {
    [, $owner] = coVacantOwner();
    [$user] = coTenant();
    $task = Task::factory()->approved()->create();

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(coInput($task, ['count_in_period' => '2027-07-01'])))->assertSessionHasErrors('lines.0.count_in_period');
    expect(app(CarryOver::class)->allowed($owner->id, coPeriod()))->toBeFalse();
});

it('stores nothing special when the worked period is chosen or the choice is left blank', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'none'], '2026-06-01');
    [$user] = coTenant();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $user, '2020-01-01');

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(coInput($task, ['count_in_period' => ''])))->assertSessionHasNoErrors();
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(coInput($task, ['count_in_period' => '2027-01-01', 'hours' => '1', 'work_date' => '2027-01-14'])))->assertSessionHasNoErrors();

    expect(Entry::query()->whereNull('count_in_period')->count())->toBe(2);
});

it('judges the person the hours count for, not the worker', function () {
    WorkHoursRulesFixture::save(['wh.carry_over' => 'vacant_nonresident'], '2026-06-01');
    [$user, $worker, $lot] = coTenant();
    [, $owner] = coVacantOwner();
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $worker, '2020-01-01');
    GroupsFixture::member($task->project->group, $owner, '2020-01-01');

    $this->actingAs($treasurer)->post('/work-hours/record', RecordForm::line(coInput($task, [
        'worker_contact_id' => $worker->id, 'credit_contact_id' => $owner->id, 'count_in_period' => '2027-07-01',
    ])))->assertSessionHasNoErrors();
    $this->actingAs($treasurer)->post('/work-hours/record', RecordForm::line(coInput($task, [
        'worker_contact_id' => $owner->id, 'credit_contact_id' => $worker->id, 'count_in_period' => '2027-07-01', 'hours' => '1',
    ])))->assertSessionHasErrors('lines.0.count_in_period');

    expect(Entry::query()->count())->toBe(1);
});

it('refuses to carry hours into the previous period once its cut-off has passed, and stops offering it (#200)', function () {
    [$tenantUser, $tenant] = coTenant();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $tenant, '2020-01-01');
    WorkHoursRulesFixture::save(['wh.carry_over' => 'everyone', 'wh.cutoff_days' => '30'], '2026-06-01');
    $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00'));

    $choices = Str::between((string) $this->actingAs($tenantUser)->get('/work-hours/record')->assertSee('Count these hours in')->getContent(), 'name="lines[0][count_in_period]"', '</select>');
    expect($choices)->toContain('Jul 2027 – Dec 2027')->not->toContain('Jul 2026 – Dec 2026');
    $this->actingAs($tenantUser)->post('/work-hours/record', RecordForm::line(coInput($task, ['work_date' => '2027-02-01', 'count_in_period' => '2026-07-01'])))->assertSessionHasErrors('lines.0.count_in_period');
    $this->actingAs($tenantUser)->post('/work-hours/record', RecordForm::line(coInput($task, ['work_date' => '2027-02-01', 'count_in_period' => '2027-07-01'])))->assertSessionHasNoErrors();

    expect(Entry::query()->sole()->count_in_period->toDateString())->toBe('2027-07-01');
});
