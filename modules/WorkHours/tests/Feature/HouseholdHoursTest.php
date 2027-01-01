<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\HouseholdFigures;
use Modules\WorkHours\Reports\HouseholdHours;
use Modules\WorkHours\Reports\PersonFigures;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24', 'wh.roles_owing' => 'owner,tenant,family']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** The rules from 1 January 2027 on, with these changes. Call it before hhPeriod(). */
function hhRules(array $overrides): void
{
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24', 'wh.roles_owing' => 'owner,tenant,family'] + $overrides, '2027-01-01');
}

function hhPeriod(): Period
{
    return app(PeriodCalendar::class)->fromKey('2027-01-01');
}

function hhPerson(string $first, string $group = 'residents'): Contact
{
    return Contact::factory()->inGroup($group)->create(['first_name' => $first, 'last_name' => 'Madeup', 'details_confirmed_at' => now()]);
}

function hhLives(Contact $person, Household $household, string $role, string $from = '2020-01-01', ?string $to = null): void
{
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => $role, 'moved_in' => $from, 'moved_out' => $to]);
}

function hhEntry(Contact $credit, float $hours): void
{
    Entry::factory()->create([
        'worker_contact_id' => $credit->id, 'credit_contact_id' => $credit->id,
        'task_id' => Task::factory()->approved()->create()->id,
        'work_date' => '2027-01-12', 'hours' => $hours,
    ]);
}

/**
 * Lot 19's shape: two co-owners, each in their own household with a family member.
 * Front: Antonia 10 h, Madeline 5 h. Back: Oscar 30 h (more than he owes), Fern nothing.
 */
function hhScene(): array
{
    $lot = Lot::factory()->create(['lot_no' => '19']);
    $front = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Front']);
    $back = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Back']);
    $people = [];
    foreach ([['Antonia', $front, 'owner'], ['Madeline', $front, 'family'], ['Oscar', $back, 'owner'], ['Fern', $back, 'family']] as [$first, $household, $role]) {
        $people[$first] = hhPerson($first);
        hhLives($people[$first], $household, $role);
    }
    foreach (['Antonia', 'Oscar'] as $owner) {
        LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $people[$owner]->id, 'owned_from' => '2015-01-01']);
    }
    hhEntry($people['Antonia'], 10);
    hhEntry($people['Madeline'], 5);
    hhEntry($people['Oscar'], 30);

    return [$lot, $front, $back, $people];
}

/** @return array<string, HouseholdFigures> */
function hhFigures(Contact $viewer, ?int $lotId = null): array
{
    $figures = app(HouseholdHours::class)->for(hhPeriod(), $viewer, $lotId);
    $byLabel = [];
    foreach ($figures as $figure) {
        expect($figure)->toBeInstanceOf(HouseholdFigures::class);
        $byLabel[$figure->label] = $figure;
    }

    return $byLabel;
}

/** @return array<string, PersonFigures> */
function hhPeople(HouseholdFigures $figure): array
{
    $byName = [];
    foreach ($figure->people as $person) {
        expect($person)->toBeInstanceOf(PersonFigures::class);
        $byName[$person->name] = $person;
    }

    return $byName;
}

it('gives an owner totals for the other household and people for their own', function () {
    [$lot, $front, $back, $people] = hhScene();

    $figures = hhFigures($people['Antonia']);

    expect(array_keys($figures))->toEqualCanonicalizing(['Front', 'Back']);
    $mine = $figures['Front'];
    expect($mine->householdId)->toBe($front->id)
        ->and($mine->lotId)->toBe($lot->id)
        ->and($mine->lotNo)->toBe('19')
        ->and($mine->owed)->toBe(48.0)
        ->and($mine->done)->toBe(15.0)
        ->and($mine->left)->toBe(33.0)
        ->and($mine->people)->toHaveCount(2);
    $mates = hhPeople($mine);
    expect($mates['Antonia Madeup']->personId)->toBe($people['Antonia']->id)
        ->and($mates['Antonia Madeup']->owed)->toBe(24.0)
        ->and($mates['Antonia Madeup']->done)->toBe(10.0)
        ->and($mates['Antonia Madeup']->left)->toBe(14.0)
        ->and($mates['Madeline Madeup']->left)->toBe(19.0);

    $theirs = $figures['Back'];
    expect($theirs->householdId)->toBe($back->id)
        ->and($theirs->owed)->toBe(48.0)
        ->and($theirs->done)->toBe(30.0)
        ->and($theirs->left)->toBe(18.0)
        ->and($theirs->people)->toBeNull();

    // Asked about one lot, only that lot's households come back.
    expect(hhFigures($people['Antonia'], $lot->id))->toHaveCount(2)
        ->and(hhFigures($people['Antonia'], Lot::factory()->create()->id))->toBe([]);
});

it('gives a resident who owns nothing only their own household', function () {
    [, $front, , $people] = hhScene();

    $figures = hhFigures($people['Madeline']);

    expect(array_keys($figures))->toBe(['Front'])
        ->and($figures['Front']->householdId)->toBe($front->id)
        ->and($figures['Front']->people)->toHaveCount(2);
});

it('gives a house-sitter nothing', function () {
    [, , $back] = hhScene();
    $sitter = hhPerson('Hugo', 'house-sitters');
    hhLives($sitter, $back, 'house_sitter', '2027-01-05');

    expect(app(HouseholdHours::class)->for(hhPeriod(), $sitter))->toBe([]);
});

it('gives an "other" stay with an expected end nothing, but an "other" home its household (#180)', function () {
    [, , $back] = hhScene();
    $stayer = hhPerson('Olga');
    Occupancy::factory()->create(['contact_id' => $stayer->id, 'household_id' => $back->id, 'role' => 'other', 'moved_in' => '2027-01-05', 'expected_until' => '2027-03-01']);
    $living = hhPerson('Otto');
    hhLives($living, $back, 'other', '2027-01-05');

    expect(app(HouseholdHours::class)->for(hhPeriod(), $stayer))->toBe([])
        ->and(app(HouseholdHours::class)->for(hhPeriod(), $stayer, $back->lot_id))->toBe([])
        ->and(array_keys(hhFigures($living)))->toBe(['Back']);
});

it('leaves lines with nothing owed and nothing done out of the people, but keeps the household', function () {
    [$lot, , $back] = hhScene();
    hhLives(hhPerson('Hugo', 'house-sitters'), $back, 'house_sitter', '2027-01-05');
    $empty = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Granny flat']);
    hhLives(hhPerson('Vera', 'house-sitters'), $empty, 'visitor', '2027-01-05');

    $figures = hhFigures(hhPerson('Audrey', 'auditors'));

    expect(array_keys(hhPeople($figures['Back'])))->toEqualCanonicalizing(['Oscar Madeup', 'Fern Madeup'])
        ->and($figures['Back']->owed)->toBe(48.0)
        ->and($figures['Granny flat']->people)->toBe([])
        ->and($figures['Granny flat']->owed)->toBe(0.0)
        ->and($figures['Granny flat']->left)->toBe(0.0);
});

it('gives a visitor nothing and leaves their stay out of the people', function () {
    [, , $back] = hhScene();
    $visitor = hhPerson('Vince');
    hhLives($visitor, $back, 'visitor', '2027-01-05');

    expect(app(HouseholdHours::class)->for(hhPeriod(), $visitor))->toBe([])
        ->and(array_keys(hhPeople(hhFigures(hhPerson('Audrey', 'auditors'))['Back'])))->toEqualCanonicalizing(['Oscar Madeup', 'Fern Madeup']);
});

it('counts nobody whose stay ended before the period or starts after it', function () {
    [, $front] = hhScene();
    $gone = hhPerson('Gina');
    hhLives($gone, $front, 'tenant', '2019-01-01', '2026-12-01');
    $later = hhPerson('Lars');
    hhLives($later, $front, 'tenant', '2027-07-15');

    $figure = hhFigures(hhPerson('Audrey', 'auditors'))['Front'];

    expect(array_keys(hhPeople($figure)))->toEqualCanonicalizing(['Antonia Madeup', 'Madeline Madeup'])
        ->and($figure->owed)->toBe(48.0)
        ->and($figure->done)->toBe(15.0)
        ->and(app(HouseholdHours::class)->for(hhPeriod(), $gone))->toBe([])
        ->and(app(HouseholdHours::class)->for(hhPeriod(), $later))->toBe([]);
});

it('gives the same figures from facts already read as from the period', function () {
    [, , , $people] = hhScene();
    $period = hhPeriod();
    $rules = WorkHoursRules::forPeriod($period, app(PolicySettings::class));
    $facts = app(PeriodFactsReader::class)->read($period, app(PeriodCalendar::class));

    expect(app(HouseholdHours::class)->fromFacts($rules, $facts, $people['Antonia']))
        ->toEqual(app(HouseholdHours::class)->for($period, $people['Antonia']));
});

it('formats hours as the pages show them', function () {
    $figure = new HouseholdFigures(1, 'Front', 1, '19', 48.0, 7.5, 40.25, null);

    expect($figure->summary())->toBe('48 h owed, 7.5 h done, 40.25 h left')
        ->and($figure->owedHours())->toBe('48 h')
        ->and((new PersonFigures(1, 'Ann', 0.0, 1234.5, 0.0))->summary())->toBe('0 h owed, 1234.5 h done, 0 h left');
});

it('gives a GM-report reader everything', function () {
    [$lot, , , $people] = hhScene();
    $auditor = hhPerson('Audrey', 'auditors');

    $figures = hhFigures($auditor);

    expect(array_keys($figures))->toEqualCanonicalizing(['Front', 'Back'])
        ->and($figures['Front']->people)->toHaveCount(2)
        ->and($figures['Back']->people)->toHaveCount(2)
        ->and(hhFigures($auditor, $lot->id))->toHaveCount(2);

    // Someone with no tie to the lot and no reports sees nothing.
    expect(app(HouseholdHours::class)->for(hhPeriod(), hhPerson('Nadia')))->toBe([]);
});

it('works out left as owed less done, never below zero', function () {
    // The rules are set before the period is first read: a period keeps the version it was minted with.
    // With all hours billed to the organisation, the overview bills no resident short; left is still owed less done.
    hhRules(['wh.org_billing' => 'all_hours']);
    hhScene();
    $back = hhPeople(hhFigures(hhPerson('Audrey', 'auditors'))['Back']);
    expect($back['Oscar Madeup']->done)->toBe(30.0)
        ->and($back['Oscar Madeup']->left)->toBe(0.0)
        ->and($back['Fern Madeup']->left)->toBe(24.0);

    $lot = Lot::factory()->create(['lot_no' => '7']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => Contact::factory()->organisation()->create()->id, 'owned_from' => '2015-01-01']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Unit A']);
    $tia = hhPerson('Tia');
    hhLives($tia, $household, 'tenant');

    $figure = hhFigures($tia)['Unit A'];

    expect($figure->owed)->toBe(24.0)
        ->and($figure->done)->toBe(0.0)
        ->and($figure->left)->toBe(24.0)
        ->and(hhPeople($figure)['Tia Madeup']->left)->toBe(24.0);
});

it('lets shared hours cover each other', function (string $offset, float $backLeft) {
    hhRules(['wh.household_offset' => $offset]);
    hhScene();

    $figures = hhFigures(hhPerson('Audrey', 'auditors'));

    // On, Oscar's 6 spare hours cover part of Fern's 24: 48 - 30. Off, each person's left added up: 0 + 24.
    expect($figures['Back']->left)->toBe($backLeft)
        ->and($figures['Front']->left)->toBe(33.0);
})->with([
    'offset on' => ['yes', 18.0],
    'offset off' => ['no', 24.0],
]);

it('shows the vacant share to owners', function () {
    $lot = Lot::factory()->create(['lot_no' => '23']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Main']);
    $victor = hhPerson('Victor');
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $victor->id, 'owned_from' => '2015-01-01']);
    $tess = hhPerson('Tess');
    hhLives($tess, $household, 'tenant', '2027-04-01');

    $figures = hhFigures($victor);

    // Empty 1 January to 31 March: 90 of 181 days of 10 h.
    expect(array_keys($figures))->toEqualCanonicalizing(['Main', 'Vacant lot share']);
    $vacant = $figures['Vacant lot share'];
    expect($vacant->householdId)->toBeNull()
        ->and($vacant->lotId)->toBe($lot->id)
        ->and($vacant->lotNo)->toBe('23')
        ->and($vacant->owed)->toBe(4.97)
        ->and($vacant->done)->toBe(0.0)
        ->and($vacant->left)->toBe(4.97)
        ->and($vacant->people)->toBeNull()
        ->and($figures['Main']->people)->toBeNull()
        ->and($figures['Main']->owed)->toBe(round(24 * 91 / 181, 2));

    // The tenant does not own the lot, so gets no vacant share.
    expect(array_keys(hhFigures($tess)))->toBe(['Main']);
});

it('gives a leaving user nothing', function () {
    [, , , $people] = hhScene();
    $people['Antonia']->login = LoginKind::LeavingUser;
    $people['Antonia']->save();

    expect(app(HouseholdHours::class)->for(hhPeriod(), $people['Antonia']))->toBe([]);
});

it('gives a report reader nothing extra when asked for own households only', function () {
    hhScene();
    $reader = hhPerson('Rita', 'finance-team');

    expect(app(HouseholdHours::class)->for(hhPeriod(), $reader, null, true))->toBe([])
        ->and(app(HouseholdHours::class)->for(hhPeriod(), $reader))->toHaveCount(2);
});

it('shows every household only with the permission for it, which the GM report does not give (#466)', function () {
    [$lot, , , $people] = hhScene();
    $outsider = hhPerson('Nadia');
    expect(Gate::forUser($outsider)->allows('view-wh-reports'))->toBeTrue()
        ->and(app(HouseholdHours::class)->for(hhPeriod(), $outsider, $lot->id))->toBe([])
        ->and(app(HouseholdHours::class)->for(hhPeriod(), $outsider))->toBe([]);

    $clerk = Contact::factory()->inNoGroup()->create();
    $group = AccessGroup::factory()->create();
    $group->tick('view-wh-lot-hours', null);
    $group->addMember($clerk, $clerk);
    expect(app(HouseholdHours::class)->for(hhPeriod(), $clerk, $lot->id))->toHaveCount(2);
});
