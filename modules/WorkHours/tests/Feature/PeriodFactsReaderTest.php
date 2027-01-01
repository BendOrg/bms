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
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\Facts\ExemptionFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\Facts\StayFact;
use Modules\WorkHours\Obligations\LotKind;
use Modules\WorkHours\Obligations\LotLine;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\ObligationWords;
use Modules\WorkHours\Obligations\OrgDeals;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFacts;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\tests\Unit\FactsBuilder;
use Tests\Support\PolicyFixture;

function pfrCalendar(): PeriodCalendar
{
    PolicyFixture::set('work-contributions', ['wh.period_months' => '6', 'wh.period_starts' => '1,7']);

    return app(PeriodCalendar::class);
}

function pfrDay(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date)->startOfDay();
}

function pfrPerson(string $first): Contact
{
    return Contact::factory()->create(['first_name' => $first, 'last_name' => 'Madeup']);
}

function pfrStay(Contact $person, Household $household, string $role, string $in, ?string $out = null): Occupancy
{
    return Occupancy::factory()->create([
        'contact_id' => $person->id, 'household_id' => $household->id, 'role' => $role, 'moved_in' => $in, 'moved_out' => $out,
    ]);
}

function pfrEntry(Contact $credit, Task $task, string $workDate, float $hours, ?string $countIn = null, ?Contact $worker = null): Entry
{
    return Entry::factory()->create([
        'worker_contact_id' => ($worker ?? $credit)->id, 'credit_contact_id' => $credit->id, 'task_id' => $task->id,
        'work_date' => $workDate, 'hours' => $hours, 'count_in_period' => $countIn,
    ]);
}

function pfrLine(array $lines, int $lotId): LotLine
{
    foreach ($lines as $line) {
        if ($line->lot->id === $lotId) {
            return $line;
        }
    }
    throw new RuntimeException("No line for lot {$lotId}");
}

/**
 * A small made-up register for Jul–Dec 2026: a mover from lot 9 to lot 2, an organisation lot 10,
 * and rows that must be left out (withdrawn, ended before, starting after the period).
 *
 * @return array<string, mixed>
 */
function pfrRegister(): array
{
    $lotA = Lot::factory()->create(['lot_no' => '9']);
    $lotB = Lot::factory()->create(['lot_no' => '2']);
    $lotC = Lot::factory()->create(['lot_no' => '10']);
    $gone = Lot::factory()->create(['lot_no' => '4']);
    $gone->withdraw('Entered by mistake');

    $hA = Household::factory()->create(['lot_id' => $lotA->id]);
    $hB = Household::factory()->create(['lot_id' => $lotB->id]);
    // A household that was once marked "does no work hours" is read like any other: hours belong to people (ruling of 16 Dec).
    Household::factory()->create(['lot_id' => $lotB->id, 'does_work_hours' => false]);
    $hC = Household::factory()->create(['lot_id' => $lotC->id]);
    Household::factory()->create(['lot_id' => $lotC->id]);
    Household::factory()->create(['lot_id' => $lotC->id])->withdraw('Entered twice');
    $hGone = Household::factory()->create(['lot_id' => $gone->id]);

    $mover = pfrPerson('Mover');
    $tenant = pfrPerson('Tenant');
    $seller = pfrPerson('Seller');
    $buyer = pfrPerson('Buyer');
    $ownerB = pfrPerson('Owner');
    $other = pfrPerson('Other');
    $org = Contact::factory()->organisation('Made-up Housing Co-op')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);

    // The mover: tenant on lot 9 until the end of September, then on lot 2.
    pfrStay($mover, $hA, 'tenant', '2026-01-01', '2026-10-01');
    pfrStay($mover, $hB, 'tenant', '2026-10-01');
    pfrStay($tenant, $hC, 'tenant', '2020-01-01');
    // Left out: withdrawn, ended before the period, starting after it, on a withdrawn lot.
    pfrStay($other, $hA, 'family', '2026-01-01')->withdraw('Wrong household');
    pfrStay($other, $hB, 'family', '2025-01-01', '2026-07-01');
    pfrStay($other, $hC, 'visitor', '2027-01-01');
    pfrStay($other, $hGone, 'owner', '2020-01-01');

    // Lot 9 sold on 1 Sep 2026; lot 2 owned throughout; lot 10 owned by the organisation.
    LotOwner::factory()->create(['lot_id' => $lotA->id, 'contact_id' => $seller->id, 'owned_from' => '2010-01-01', 'owned_to' => '2026-09-01']);
    $buyerOwns = LotOwner::factory()->create(['lot_id' => $lotA->id, 'contact_id' => $buyer->id, 'owned_from' => '2026-09-01']);
    $ownerBOwns = LotOwner::factory()->create(['lot_id' => $lotB->id, 'contact_id' => $ownerB->id, 'owned_from' => '2015-01-01']);
    // The buyer's choice starts with their ownership; owner B's in force at the period start wins over a withdrawn and a later one.
    CurrencyChoice::factory()->create(['lot_owner_id' => $buyerOwns->id, 'currency' => 'dollars', 'effective_from' => '2026-09-01']);
    CurrencyChoice::factory()->create(['lot_owner_id' => $ownerBOwns->id, 'currency' => 'alternative', 'effective_from' => '2026-01-01']);
    CurrencyChoice::factory()->create(['lot_owner_id' => $ownerBOwns->id, 'currency' => 'dollars', 'effective_from' => '2026-08-01'])->withdraw('Wrong date');
    CurrencyChoice::factory()->create(['lot_owner_id' => $ownerBOwns->id, 'currency' => 'dollars', 'effective_from' => '2027-01-01']);
    LotOwner::factory()->create(['lot_id' => $lotC->id, 'contact_id' => $org->id, 'owned_from' => '2010-01-01']);
    // Left out: ended before the period, withdrawn.
    LotOwner::factory()->create(['lot_id' => $lotB->id, 'contact_id' => $other->id, 'owned_from' => '2005-01-01', 'owned_to' => '2015-01-01']);
    LotOwner::factory()->create(['lot_id' => $lotB->id, 'contact_id' => $other->id, 'owned_from' => '2016-01-01'])->withdraw('Wrong lot');

    Exemption::factory()->create(['contact_id' => $tenant->id, 'from_date' => '2026-08-01', 'to_date' => '2026-12-31', 'share' => 0.5, 'decision_ref' => 'CC 3 Mar 2026']);
    Exemption::factory()->create(['contact_id' => $tenant->id, 'from_date' => '2026-01-01', 'to_date' => '2026-06-30', 'share' => 1, 'decision_ref' => 'Ended']);
    Exemption::factory()->create(['contact_id' => $tenant->id, 'from_date' => '2027-01-01', 'share' => 1, 'decision_ref' => 'Later']);
    Exemption::factory()->create(['contact_id' => $tenant->id, 'from_date' => '2026-01-01', 'share' => 1, 'decision_ref' => 'Gone'])->withdraw('Wrong person');

    $listed = Task::factory()->approved()->create();
    $closed = Task::factory()->closed()->create();
    $declined = Task::factory()->declined()->create();
    $withdrawnTask = Task::factory()->approved()->create();
    $withdrawnTask->withdraw('Added twice');

    // The mover's 12 counted hours: one entry worked by someone else for them.
    pfrEntry($mover, $listed, '2026-08-10', 4);
    pfrEntry($mover, $closed, '2026-11-01', 8, null, $tenant);
    // Left out: declined task, withdrawn task, withdrawn entry, carried into the next period, after the period.
    pfrEntry($mover, $declined, '2026-08-11', 5);
    pfrEntry($mover, $withdrawnTask, '2026-08-12', 3);
    pfrEntry($mover, $listed, '2026-08-13', 2)->withdraw('Entered twice');
    pfrEntry($mover, $listed, '2026-12-20', 6, '2027-01-01');
    pfrEntry($mover, $listed, '2027-01-05', 7);
    // The tenant: one entry carried in from the previous period, one in it.
    pfrEntry($tenant, $listed, '2026-06-25', 1.5, '2026-07-01');
    pfrEntry($tenant, $listed, '2026-09-09', 2.25);

    return compact('lotA', 'lotB', 'lotC', 'mover', 'tenant', 'seller', 'buyer', 'ownerB', 'other', 'org');
}

function pfrRead(): PeriodFacts
{
    $calendar = pfrCalendar();

    return app(PeriodFactsReader::class)->read($calendar->containing('2026-08-15'), $calendar);
}

it('reads the lots in lot-number order', function () {
    $r = pfrRegister();
    $f = pfrRead();

    expect($f->period->key())->toBe('2026-07-01')
        ->and(array_keys($f->lots))->toBe([$r['lotB']->id, $r['lotA']->id, $r['lotC']->id])
        ->and($f->lots[$r['lotA']->id]->lotNo)->toBe('9');
});

it('reads the stays overlapping the period, with the last day lived there', function () {
    $r = pfrRegister();
    $f = pfrRead();
    $household = fn (Lot $lot, int $n = 0): int => Household::where('lot_id', $lot->id)->orderBy('id')->pluck('id')[$n];

    expect($f->stays)->toEqual([
        new StayFact($r['mover']->id, $r['lotA']->id, $household($r['lotA']), 'tenant', pfrDay('2026-01-01'), pfrDay('2026-09-30')),
        new StayFact($r['mover']->id, $r['lotB']->id, $household($r['lotB']), 'tenant', pfrDay('2026-10-01'), null, true),
        new StayFact($r['tenant']->id, $r['lotC']->id, $household($r['lotC']), 'tenant', pfrDay('2020-01-01'), null, true),
    ]);
});

it('reads the ownerships overlapping the period, with the invoice tick and the owner\'s name', function () {
    $r = pfrRegister();
    $f = pfrRead();

    expect($f->ownerships)->toEqual([
        new OwnershipFact($r['lotA']->id, $r['seller']->id, false, 'Seller Madeup', false, pfrDay('2010-01-01'), pfrDay('2026-08-31')),
        new OwnershipFact($r['lotA']->id, $r['buyer']->id, false, 'Buyer Madeup', true, pfrDay('2026-09-01'), null, 'dollars'),
        new OwnershipFact($r['lotB']->id, $r['ownerB']->id, false, 'Owner Madeup', true, pfrDay('2015-01-01'), null, 'alternative'),
        new OwnershipFact($r['lotC']->id, $r['org']->id, true, 'Made-up Housing Co-op (Jane Smith)', true, pfrDay('2010-01-01'), null),
    ]);
});

it('reads the exemptions overlapping the period', function () {
    $r = pfrRegister();
    $f = pfrRead();

    expect($f->exemptions)->toEqual([
        new ExemptionFact($r['tenant']->id, pfrDay('2026-08-01'), pfrDay('2026-12-31'), 0.5, 'CC 3 Mar 2026'),
    ]);
});

it('reads the people named in the facts', function () {
    $r = pfrRegister();
    $f = pfrRead();

    $ids = array_keys($f->people);
    sort($ids);
    $expected = [$r['mover']->id, $r['tenant']->id, $r['seller']->id, $r['buyer']->id, $r['ownerB']->id];
    sort($expected);

    expect($ids)->toBe($expected)
        ->and($f->people[$r['mover']->id]->name)->toBe('Mover Madeup');
});

it('counts hours on counting tasks in the period, leaving out declined, withdrawn and carried entries', function () {
    $r = pfrRegister();
    $f = pfrRead();

    expect($f->hoursDone)->toBe([$r['mover']->id => 12.0, $r['tenant']->id => 3.75]);
});

it('gives the overview the mover split', function () {
    $r = pfrRegister();
    OrgDeal::factory()->create(['contact_id' => Contact::query()->where('organisation_name', 'Made-up Housing Co-op')->sole()->id, 'from_date' => '2026-07-01']);
    $f = pfrRead();

    $o = (new ObligationCalculator(FactsBuilder::rules([
        'hoursPerVacantLotPeriod' => 24.0,
        'ratePerHour' => 25.0,
        'billTo' => 'lot_owner',
        'orgBilling' => 'all_hours',
        'orgPassOn' => 'worked',
        'orgPassOnTo' => 'BENCH',
    ])))->overview($f);

    $mover = fn (LotLine $line) => array_values(array_filter($line->people, fn ($p) => $p->personId === $r['mover']->id))[0];
    $a = $mover(pfrLine($o->lots, $r['lotA']->id));
    $b = $mover(pfrLine($o->lots, $r['lotB']->id));
    $org = pfrLine($o->lots, $r['lotC']->id);

    expect([$a->owed, $a->done, $a->short])->toBe([12.0, 6.0, 6.0])
        ->and([$b->owed, $b->done, $b->short])->toBe([12.0, 6.0, 6.0])
        ->and(ObligationWords::notes($a->notes))->toContain('also owed hours in another lot this period')
        ->and(pfrLine($o->lots, $r['lotA']->id)->billTo)->toBe('Buyer Madeup')
        ->and($org->kind)->toBe(LotKind::Organisation)
        ->and($org->billTo)->toBe('Made-up Housing Co-op (Jane Smith)')
        // Lot 10's second household had nobody living in it, so only the tenant's household counts (#202).
        ->and($org->amount)->toBe(600.0);
});

it('reads one query per table', function () {
    pfrRegister();
    $calendar = pfrCalendar();
    $period = $calendar->containing('2026-08-15');

    DB::enableQueryLog();
    app(PeriodFactsReader::class)->read($period, $calendar);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    $tables = array_map(fn (string $sql): string => preg_match('/from [`"]?(\w+)/i', $sql, $m) ? $m[1] : $sql,
        array_values(array_filter($queries, fn (string $sql): bool => ! str_contains($sql, 'policies') && ! str_contains($sql, 'policy_version'))));

    expect($tables)->toHaveCount(count(array_unique($tables)))
        ->and($tables)->toContain('lots', 'households', 'occupancies', 'lot_owners', 'contacts', 'wh_exemptions', 'wh_entries', 'wh_tasks');
});

it('refuses a period that is not one of the calendar\'s', function () {
    $calendar = pfrCalendar();
    $odd = new Period(pfrDay('2026-08-01'), pfrDay('2026-12-31'));

    expect(fn () => app(PeriodFactsReader::class)->read($odd, $calendar))->toThrow(InvalidArgumentException::class);
});

it('keeps a withdrawn contact\'s stays, ownerships, exemptions and hours in past periods (#201)', function () {
    $calendar = pfrCalendar();
    $period = $calendar->containing(pfrDay('2026-08-01'));
    $lot = Lot::factory()->create(['lot_no' => '9']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    $former = pfrPerson('Former');
    $owner = pfrPerson('Owner');
    pfrStay($former, $household, 'tenant', '2020-01-01', '2026-10-01');
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $former->id, 'owned_from' => '2026-07-01', 'owned_to' => '2026-08-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2026-08-01']);
    Exemption::factory()->create(['contact_id' => $former->id, 'from_date' => '2026-07-01', 'to_date' => '2026-07-31', 'share' => 1, 'decision_ref' => 'Made-up']);
    pfrEntry($former, Task::factory()->approved()->create(), '2026-08-10', 3);

    $before = app(PeriodFactsReader::class)->read($period, $calendar);
    $former->withdraw('Made-up: left long ago');
    $after = app(PeriodFactsReader::class)->read($period, $calendar);

    expect($after)->toEqual($before)
        ->and($after->people)->toHaveKey($former->id)
        ->and($after->hoursDone[$former->id])->toBe(3.0);
});

it('bills an organisation-owned lot to its contact', function () {
    // The work-hours case "an organisation lot with two work-hour households and two tenants", from the register.
    PolicyFixture::set('work-contributions', ['wh.period_months' => '6', 'wh.period_starts' => '1,7']);
    $lot = Lot::factory()->create(['lot_no' => '10']);
    foreach (['Tenantone', 'Tenanttwo'] as $first) {
        $household = Household::factory()->create(['lot_id' => $lot->id]);
        $tenant = Contact::factory()->create(['first_name' => $first, 'last_name' => 'Madeup']);
        Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    }
    $org = Contact::factory()->organisation('Made-up Housing Co-op')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id, 'owned_from' => '2010-01-01']);

    $calendar = app(PeriodCalendar::class);
    $facts = app(PeriodFactsReader::class)->read($calendar->containing('2026-08-15'), $calendar);
    $calculator = new ObligationCalculator(FactsBuilder::rules(['ratePerHour' => 25.0, 'orgBilling' => 'shortfall']));
    $lines = $calculator->shortfall($calculator->overview($facts));

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->payer)->toBe('Made-up Housing Co-op (Jane Smith)')
        ->and($lines[0]->hours)->toBe(48.0);
});

function pfrOrgWithLot(): Contact
{
    PolicyFixture::set('work-contributions', ['wh.period_months' => '6', 'wh.period_starts' => '1,7']);
    $lot = Lot::factory()->create(['lot_no' => '10']);
    $org = Contact::factory()->organisation('Made-up Housing Co-op')->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id, 'owned_from' => '2010-01-01']);

    return $org;
}

it('says which organisations pool, with the date their deal took effect (#408)', function () {
    $org = pfrOrgWithLot();
    OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2026-07-01', 'pools' => true]);

    $calendar = app(PeriodCalendar::class);
    $facts = app(PeriodFactsReader::class)->read($calendar->containing('2026-08-15'), $calendar);

    expect(array_keys($facts->pooling))->toBe([$org->id])
        ->and($facts->pooling[$org->id]->toDateString())->toBe('2026-07-01');
});

it('says which organisations are exempt, apart from those with the deal (#451)', function () {
    $org = pfrOrgWithLot();
    OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2026-07-01', 'pools' => false, 'exempt' => true]);

    $calendar = app(PeriodCalendar::class);
    $facts = app(PeriodFactsReader::class)->read($calendar->containing('2026-08-15'), $calendar);

    expect(array_keys($facts->exempt))->toBe([$org->id])->and($facts->pooling)->toBe([]);
});

it('leaves out an organisation whose deal starts after the period began (#408)', function () {
    $org = pfrOrgWithLot();
    OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2026-07-02', 'pools' => true]);

    $calendar = app(PeriodCalendar::class);
    $facts = app(PeriodFactsReader::class)->read($calendar->containing('2026-08-15'), $calendar);

    expect($facts->pooling)->toBe([]);
});

it('never reads a deal row of a person (#408)', function () {
    PolicyFixture::set('work-contributions', ['wh.period_months' => '6', 'wh.period_starts' => '1,7']);
    $lot = Lot::factory()->create(['lot_no' => '11']);
    $person = pfrPerson('Solo');
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2010-01-01']);
    OrgDeal::factory()->create(['contact_id' => $person->id, 'from_date' => '2026-07-01', 'pools' => true]);

    $calendar = app(PeriodCalendar::class);
    $facts = app(PeriodFactsReader::class)->read($calendar->containing('2026-08-15'), $calendar);

    expect($facts->pooling)->toBe([]);
});

it('builds the billed periods, the deals and the reader without a loop between them', function () {
    // BilledPeriods reads the period facts, and OrgDeals' writers need BilledPeriods: the reader must not need OrgDeals.
    expect(app(BilledPeriods::class))->toBeInstanceOf(BilledPeriods::class)
        ->and(app(OrgDeals::class))->toBeInstanceOf(OrgDeals::class)
        ->and(app(PeriodFactsReader::class))->toBeInstanceOf(PeriodFactsReader::class);
});
