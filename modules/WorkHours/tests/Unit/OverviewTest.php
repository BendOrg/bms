<?php

use Modules\Core\Settings\MissingPolicySetting;
use Modules\WorkHours\Obligations\BillMode;
use Modules\WorkHours\Obligations\LotKind;
use Modules\WorkHours\Obligations\LotLine;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\ObligationWords;
use Modules\WorkHours\Obligations\PeriodOverview;
use Modules\WorkHours\Obligations\PersonLine;
use Modules\WorkHours\Obligations\UnknownSettingValue;
use Modules\WorkHours\tests\Unit\FactsBuilder;

/**
 * The overview's rules: rate 25, the lot owner billed, organisation lots pay for all hours
 * and the value of hours worked is passed on to BENCH.
 *
 * @param  array<string, mixed>  $overrides
 */
function ovCalculator(array $overrides = []): ObligationCalculator
{
    return new ObligationCalculator(FactsBuilder::rules(array_merge([
        'hoursPerVacantLotPeriod' => 24.0,
        'ratePerHour' => 25.0,
        'billTo' => 'lot_owner',
        'orgBilling' => 'all_hours',
        'orgPassOn' => 'worked',
        'orgPassOnTo' => 'BENCH',
    ], $overrides)));
}

function ovLot(PeriodOverview $o, int $lotId): LotLine
{
    foreach ($o->lots as $line) {
        if ($line->lot->id === $lotId) {
            return $line;
        }
    }
    throw new RuntimeException("No line for lot {$lotId}");
}

/**
 * @return list<PersonLine>
 */
function ovPeople(LotLine $line, int $personId): array
{
    return array_values(array_filter($line->people, fn (PersonLine $p): bool => $p->personId === $personId));
}

/** An organisation lot with two work-hour households and two tenants. */
function ovOrgLot(float $doneA, float $doneB): FactsBuilder
{
    return FactsBuilder::halfYear()->lot(10)
        ->person(1)->person(2)
        ->stay(1, 10, 'tenant', '2020-01-01', null, 1)
        ->stay(2, 10, 'tenant', '2020-01-01', null, 2)
        ->owner(10, 7, '2010-01-01', null, true)->pools(7, '2010-01-01')
        ->done(1, $doneA)->done(2, $doneB);
}

it('splits a mover\'s hours between the two lots', function () {
    $f = FactsBuilder::halfYear()->person(1)
        ->stay(1, 10, 'tenant', '2026-01-01', '2026-09-30')
        ->stay(1, 20, 'tenant', '2026-10-01')
        ->done(1, 12)->build();

    $o = ovCalculator()->overview($f);
    $a = ovLot($o, 10);
    $b = ovLot($o, 20);

    expect([$a->owed, $a->done, $a->short])->toBe([12.0, 6.0, 6.0])
        ->and([$b->owed, $b->done, $b->short])->toBe([12.0, 6.0, 6.0])
        ->and($o->totals()['short'])->toBe(12.0)
        ->and(ObligationWords::notes($a->people[0]->notes))->toContain('also owed hours in another lot this period');
});

it('bills the owner of a lot without residents for the vacant-lot hours', function () {
    $f = FactsBuilder::halfYear()->person(5)->person(6)
        ->lot(10)
        ->owner(10, 5, '2015-01-01')
        ->stay(6, 20, 'owner', '2015-01-01')
        ->stay(5, 20, 'house_sitter', '2026-01-01')
        ->owner(20, 6, '2015-01-01')
        ->done(5, 10)->build();

    $o = ovCalculator()->overview($f);
    $vacant = ovLot($o, 10);
    $line = ovPeople($vacant, 5)[0];
    $home = ovPeople(ovLot($o, 20), 5)[0];

    expect($vacant->kind)->toBe(LotKind::Vacant)
        ->and([$line->owed, $line->done, $line->short])->toBe([24.0, 10.0, 14.0])
        ->and(ObligationWords::notes($line->notes))->toBe(['owner of a vacant lot'])
        ->and($vacant->billTo)->toBe('Person 5')
        ->and($vacant->amount)->toBe(350.0)
        ->and([$home->owed, $home->done])->toBe([0.0, 0.0]);
});

it('counts the days a lot is left without residents', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(5)
        ->stay(1, 10, 'tenant', '2020-01-01', '2026-09-30')
        ->owner(10, 5, '2015-01-01')->build();
    $calc = ovCalculator();

    $line = ovLot($calc->overview($f), 10);
    $owner = ovPeople($line, 5)[0];

    expect($calc->vacantDays($f, 10))->toBe(92)
        ->and($owner->owed)->toBe(12.0)
        ->and(ObligationWords::notes($owner->notes))->toBe(['owner – lot without residents for 92 days'])
        ->and($line->kind)->toBe(LotKind::Residents);
});

it('bills an organisation for all the hours its households owe', function () {
    $line = ovLot(ovCalculator()->overview(ovOrgLot(6, 4)->build()), 10);

    expect($line->kind)->toBe(LotKind::Organisation)
        ->and($line->billTo)->toBe('Organisation 7')
        ->and($line->payerPersonId)->toBeNull()
        ->and($line->amount)->toBe(1200.0)
        ->and($line->passOn)->toBe(250.0)
        ->and($line->passOnTo)->toBe('BENCH')
        ->and($line->short)->toBe(0.0)
        ->and(array_map(fn (PersonLine $p): float => $p->short, $line->people))->toBe([0.0, 0.0]);
});

it('bills an organisation lot under each of the other arrangements', function () {
    $f = ovOrgLot(10, 8)->build();

    $shortfall = ovLot(ovCalculator(['orgBilling' => 'shortfall'])->overview($f), 10);
    $residents = ovLot(ovCalculator(['orgBilling' => 'residents'])->overview($f), 10);
    $none = ovLot(ovCalculator(['orgBilling' => 'none'])->overview($f), 10);
    $own = ovLot(ovCalculator(['orgRate' => 30.0, 'orgPassOn' => 'received'])->overview($f), 10);

    expect($shortfall->short)->toBe(30.0)
        ->and($shortfall->amount)->toBe(750.0)
        ->and($shortfall->billTo)->toBe('Organisation 7')
        ->and($residents->billTo)->toBe('each person')
        ->and($residents->amount)->toBe(750.0)
        ->and($none->billTo)->toBe('not billed')
        ->and([$none->amount, $none->short, $none->passOn])->toBe([0.0, 0.0, 0.0])
        ->and($own->amount)->toBe(1440.0)
        ->and($own->passOn)->toBe(1440.0);
});

it('lets one adult\'s extra hours cover another\'s in the household when the rules say so', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(2)
        ->stay(1, 10, 'owner', '2020-01-01')
        ->stay(2, 10, 'owner', '2020-01-01')
        ->owner(10, 1, '2020-01-01')
        ->done(1, 30)->done(2, 10)->build();

    expect(ovLot(ovCalculator(['householdOffset' => true])->overview($f), 10)->short)->toBe(8.0)
        ->and(ovLot(ovCalculator()->overview($f), 10)->short)->toBe(14.0);
});

it('bills the owner marked as receiving the invoice', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(2)
        ->stay(1, 10, 'owner', '2020-01-01')
        ->owner(10, 1, '2020-01-01', null, false, false)
        ->owner(10, 2, '2020-01-01')
        ->build();

    $line = ovLot(ovCalculator()->overview($f), 10);

    expect($line->billTo)->toBe('Person 2')
        ->and($line->payerPersonId)->toBe(2)
        ->and($line->amount)->toBe(600.0);
});

it('lists each person short when each person is billed', function () {
    $f = FactsBuilder::halfYear()->person(1, 'Ada Lane')->person(2, 'Bo Reed')->person(3, 'Cy Moss')
        ->stay(1, 10, 'owner', '2020-01-01')
        ->stay(2, 10, 'owner', '2020-01-01')
        ->stay(3, 10, 'owner', '2020-01-01')
        ->owner(10, 1, '2020-01-01')
        ->done(1, 20)->done(2, 24)->build();
    $calc = ovCalculator(['billTo' => 'person']);

    $o = $calc->overview($f);
    $lines = $calc->shortfall($o);

    expect(ovLot($o, 10)->billTo)->toBe('each person')
        ->and(ovLot($o, 10)->payerPersonId)->toBeNull()
        ->and(array_map(fn ($l) => [$l->payer, $l->lotNo, $l->hours, $l->amount], $lines))->toBe([
            ['Ada Lane', '10', 4.0, 100.0],
            ['Cy Moss', '10', 24.0, 600.0],
        ]);
});

it('lists one line per lot when the lot owner is billed', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(5)
        ->stay(1, 10, 'tenant', '2020-01-01')
        ->owner(10, 5, '2015-01-01')
        ->done(1, 20)->build();
    $calc = ovCalculator();

    $lines = $calc->shortfall($calc->overview($f));

    expect(count($lines))->toBe(1)
        ->and([$lines[0]->payer, $lines[0]->lotNo, $lines[0]->hours, $lines[0]->amount])->toBe(['Person 5', '10', 4.0, 100.0]);
});

it('bills nothing when billing is off', function () {
    $f = ovOrgLot(0, 0)
        ->person(3)->stay(3, 20, 'owner', '2020-01-01')->owner(20, 3, '2020-01-01')
        ->build();
    $calc = ovCalculator(['billingOn' => false]);

    $o = $calc->overview($f);

    expect(ovLot($o, 10)->amount)->toBe(0.0)
        ->and(ovLot($o, 10)->passOn)->toBe(0.0)
        ->and(ovLot($o, 20)->amount)->toBe(0.0)
        ->and(ovLot($o, 20)->short)->toBe(24.0)
        ->and($o->totals()['amount'])->toBe(0.0)
        ->and($calc->shortfall($o))->toBe([]);
});

it('still lists a lot with nobody on it and no owner', function () {
    $f = FactsBuilder::halfYear()->lot(30)->build();

    $line = ovLot(ovCalculator()->overview($f), 30);

    expect($line->people)->toBe([])
        ->and([$line->owed, $line->done, $line->short, $line->amount])->toBe([0.0, 0.0, 0.0, 0.0])
        ->and($line->payerPersonId)->toBeNull();
});

it('adds the vacant-lot hours to the owner\'s own figure', function () {
    $f = FactsBuilder::halfYear()->person(5)
        ->lot(10)->owner(10, 5, '2015-01-01')
        ->stay(5, 20, 'tenant', '2026-10-01')
        ->build();

    $mine = ovCalculator()->myHours($f, 5);

    expect($mine->hours)->toBe(36.0)
        ->and(ObligationWords::notes($mine->notes))->toBe(['part of the period (92 days)', 'owner of lot 10, which has no residents']);
});

it('notes the days without residents in the owner\'s own figure', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(5)
        ->stay(1, 10, 'tenant', '2020-01-01', '2026-09-30')
        ->owner(10, 5, '2015-01-01')->build();

    $mine = ovCalculator()->myHours($f, 5);

    expect($mine->hours)->toBe(12.0)
        ->and(ObligationWords::notes($mine->notes))->toBe(['owner of lot 10, without residents for 92 days']);
});

it('counts each person\'s hours once in the totals', function () {
    $f = FactsBuilder::halfYear()->person(5)
        ->lot(10)->owner(10, 5, '2015-01-01')
        ->stay(5, 20, 'owner', '2015-01-01')->owner(20, 5, '2015-01-01')
        ->done(5, 30)->build();

    $o = ovCalculator()->overview($f);
    $home = ovLot($o, 20);
    $vacant = ovLot($o, 10);

    expect([$home->owed, $home->done, $home->short, $home->amount])->toBe([24.0, 30.0, 0.0, 0.0])
        ->and([$vacant->owed, $vacant->done, $vacant->short, $vacant->amount])->toBe([24.0, 6.0, 18.0, 450.0])
        ->and($o->totals())->toBe(['owed' => 48.0, 'done' => 30.0, 'short' => 18.0, 'amount' => 450.0, 'passOn' => 0.0]);
});

it('bills each person their share of the household\'s shortfall when hours are shared', function () {
    $f = FactsBuilder::halfYear()->person(1, 'Ada Lane')->person(2, 'Bo Reed')
        ->stay(1, 10, 'owner', '2020-01-01')
        ->stay(2, 10, 'owner', '2020-01-01')
        ->owner(10, 1, '2020-01-01')
        ->done(1, 30)->done(2, 10)->build();
    $calc = ovCalculator(['billTo' => 'person', 'householdOffset' => true]);

    $o = $calc->overview($f);
    $lines = $calc->shortfall($o);

    expect(ovLot($o, 10)->short)->toBe(8.0)
        ->and(ovLot($o, 10)->amount)->toBe(200.0)
        ->and(array_map(fn ($l) => [$l->payer, $l->hours, $l->amount], $lines))->toBe([['Bo Reed', 8.0, 200.0]]);
});

it('shares a household\'s shortfall among those short in proportion to their own', function () {
    $f = FactsBuilder::halfYear()->person(1, 'Ada Lane')->person(2, 'Bo Reed')->person(3, 'Cy Moss')
        ->stay(1, 10, 'owner', '2020-01-01')
        ->stay(2, 10, 'owner', '2020-01-01')
        ->stay(3, 10, 'owner', '2020-01-01')
        ->stay(4, 10, 'tenant', '2020-01-01', null, 99)
        ->person(4, 'Di Fry')
        ->owner(10, 1, '2020-01-01')
        ->done(1, 30)->done(2, 10)->done(3, 20)->done(4, 4)->build();
    $calc = ovCalculator(['billTo' => 'person', 'householdOffset' => true]);

    $o = $calc->overview($f);
    $lines = $calc->shortfall($o);
    $hours = array_sum(array_map(fn ($l) => $l->hours, $lines));

    expect(array_map(fn ($l) => [$l->payer, $l->hours, $l->amount], $lines))->toBe([
        ['Bo Reed', 9.33, 233.25],
        ['Cy Moss', 2.67, 66.75],
        ['Di Fry', 20.0, 500.0],
    ])
        ->and(ovLot($o, 10)->short)->toBe(32.0)
        ->and(round($hours, 2))->toBe(32.0)
        ->and(ovLot($o, 10)->amount)->toBe(800.0);
});

it('lists whose hours a lot owner is billed for in the shortfall description', function () {
    $f = FactsBuilder::halfYear()->person(1, 'Alex Smith')->person(2, 'Sam Smith')->person(5, 'Olive Owner')
        ->stay(1, 10, 'tenant', '2020-01-01', null, 1)
        ->stay(2, 10, 'tenant', '2020-01-01', null, 2)
        ->owner(10, 5, '2015-01-01')
        ->done(1, 20)->done(2, 21.5)->done(5, 24)->build();
    $calc = ovCalculator(['householdOffset' => false]);

    $lines = $calc->shortfall($calc->overview($f));

    expect(count($lines))->toBe(1)
        ->and($lines[0]->payer)->toBe('Person 5')
        ->and($lines[0]->description)->toBe('work hours short, '.$f->period->label().': Alex Smith 4 h, Sam Smith 2.5 h');
});

it('words the vacant-lot hours in the shortfall description', function () {
    $f = FactsBuilder::halfYear()->person(5, 'Olive Owner')->person(6)
        ->lot(10)
        ->owner(10, 5, '2015-01-01')
        ->stay(5, 20, 'tenant', '2015-01-01')
        ->owner(20, 6, '2015-01-01')
        ->done(5, 34)->build();
    $calc = ovCalculator();

    $lines = $calc->shortfall($calc->overview($f));

    expect(array_map(fn ($l) => [$l->payer, $l->lotNo, $l->description], $lines))->toBe([
        ['Person 5', '10', 'work hours short, '.$f->period->label().': vacant lot 14 h'],
    ]);
});

it('has only the owner who receives the invoice owe hours for an empty lot when the setting says one (#72)', function () {
    $f = FactsBuilder::halfYear()->person(5)->person(6)
        ->lot(10)->owner(10, 5, '2015-01-01', receivesInvoice: false)->owner(10, 6, '2016-01-01', receivesInvoice: true)
        ->build();
    $calculator = ovCalculator(['vacantLotOwnersOwing' => 'one']);

    $line = ovLot($calculator->overview($f), 10);

    expect(array_map(fn (PersonLine $p) => $p->personId, $line->people))->toBe([6])
        ->and($calculator->myHours($f, 5)->hours)->toBe(0.0)
        ->and($calculator->myHours($f, 6)->hours)->toBe(24.0);
});

it('has every owner owe hours for an empty lot when the setting says each (#72)', function () {
    $f = FactsBuilder::halfYear()->person(5)->person(6)
        ->lot(10)->owner(10, 5, '2015-01-01', receivesInvoice: false)->owner(10, 6, '2016-01-01', receivesInvoice: true)
        ->build();
    $calculator = ovCalculator(['vacantLotOwnersOwing' => 'each']);

    $line = ovLot($calculator->overview($f), 10);

    expect(array_map(fn (PersonLine $p) => $p->personId, $line->people))->toBe([5, 6])
        ->and($line->owed)->toBe(48.0)
        ->and($calculator->myHours($f, 5)->hours)->toBe(24.0)
        ->and($calculator->myHours($f, 6)->hours)->toBe(24.0);
});

it('stops on an unknown value for the vacant-lot owners setting (#72)', function () {
    $f = FactsBuilder::halfYear()->person(5)->lot(10)->owner(10, 5, '2015-01-01')->build();

    ovCalculator(['vacantLotOwnersOwing' => 'some'])->overview($f);
})->throws(UnknownSettingValue::class, "Unknown value 'some' for the policy setting 'wh.vacant_lot_owners_owing'.");

it('bills each household\'s shortfall to the resident who receives its bills (#72)', function () {
    $f = FactsBuilder::halfYear()
        ->person(1, 'Ada Lane')->person(2, 'Bo Reed')->person(3, 'Cy Moss')
        ->stay(1, 10, 'tenant', '2020-01-01', householdId: 101)
        ->stay(2, 10, 'family', '2020-01-01', householdId: 101, receivesBills: true)
        ->stay(3, 10, 'tenant', '2020-01-01', householdId: 102, receivesBills: true)
        ->owner(10, 9, '2015-01-01')
        ->done(1, 20)->done(3, 10)->build();
    $calc = ovCalculator(['billTo' => 'household']);

    $o = $calc->overview($f);

    expect(ovLot($o, 10)->billTo)->toBe('each household')
        ->and(ovLot($o, 10)->payerPersonId)->toBeNull()
        ->and(array_map(fn ($l) => [$l->payer, $l->lotNo, $l->hours, $l->amount, $l->description], $calc->shortfall($o)))->toBe([
            ['Bo Reed', '10', 28.0, 700.0, 'work hours short, '.$o->period->label().': Ada Lane 4 h, Bo Reed 24 h'],
            ['Cy Moss', '10', 14.0, 350.0, 'work hours short, '.$o->period->label().': Cy Moss 14 h'],
        ]);
});

it('bills a household with nobody ticked to its first resident (#72)', function () {
    $f = FactsBuilder::halfYear()->person(1, 'Ada Lane')->person(2, 'Bo Reed')
        ->stay(2, 10, 'tenant', '2021-01-01', householdId: 101)
        ->stay(1, 10, 'tenant', '2020-01-01', householdId: 101)
        ->owner(10, 9, '2015-01-01')->build();
    $calc = ovCalculator(['billTo' => 'household']);

    expect(array_map(fn ($l) => $l->payer, $calc->shortfall($calc->overview($f))))->toBe(['Ada Lane']);
});

it('bills the ticked resident still living there, not one who left with a stale tick (#72)', function () {
    $f = FactsBuilder::halfYear()->person(1, 'Ada Lane')->person(3, 'Cy Moss')
        ->stay(1, 10, 'tenant', '2020-01-01', '2026-08-31', householdId: 101, receivesBills: true)
        ->stay(3, 10, 'tenant', '2026-09-01', householdId: 101, receivesBills: true)
        ->owner(10, 9, '2015-01-01')->build();
    $calc = ovCalculator(['billTo' => 'household']);

    expect(array_map(fn ($l) => $l->payer, $calc->shortfall($calc->overview($f))))->toBe(['Cy Moss']);
});

it('names each owner on the invoice when several owe hours for an empty lot (#72)', function () {
    $f = FactsBuilder::halfYear()->person(5, 'Eve Hart')->person(6, 'Finn Hart')
        ->lot(10)->owner(10, 5, '2015-01-01', receivesInvoice: false)->owner(10, 6, '2016-01-01', receivesInvoice: true)
        ->build();
    $calc = ovCalculator(['vacantLotOwnersOwing' => 'each']);

    $line = $calc->shortfall($calc->overview($f))[0];

    expect($line->description)->toEndWith(': vacant lot (Eve Hart) 24 h, vacant lot (Finn Hart) 24 h');
});

it('shows the currency the billed owner pays in, by name (#72 follow-up)', function () {
    $f = FactsBuilder::halfYear()->person(1)
        ->stay(1, 10, 'tenant', '2020-01-01')->owner(10, 5, '2015-01-01', currency: 'alternative')
        ->stay(1, 11, 'tenant', '2020-01-01')->owner(11, 6, '2015-01-01', currency: 'dollars')
        ->lot(12)->owner(12, 7, '2015-01-01')
        ->build();
    $calc = ovCalculator();
    $o = $calc->overview($f);

    expect(ovLot($o, 10)->payerCurrency)->toBe('Sapphs')
        ->and(ovLot($o, 11)->payerCurrency)->toBe('Dollars')
        ->and(ovLot($o, 12)->payerCurrency)->toBe('not recorded')
        ->and(array_map(fn ($l) => [$l->lotNo, $l->currency], $calc->shortfall($o)))->toBe([
            ['10', 'Sapphs'], ['11', 'Dollars'], ['12', 'not recorded'],
        ]);
});

it('has no payer currency when each person is billed (#72 follow-up)', function () {
    $f = FactsBuilder::halfYear()->person(1)->stay(1, 10, 'tenant', '2020-01-01')->owner(10, 5, '2015-01-01', currency: 'alternative')->build();
    $calc = ovCalculator(['billTo' => 'person']);
    $o = $calc->overview($f);

    expect(ovLot($o, 10)->payerCurrency)->toBeNull()
        ->and(array_map(fn ($l) => $l->currency, $calc->shortfall($o)))->toBe(['']);
});

it('needs the alternative currency name only when an owner pays in it (#72 follow-up)', function () {
    $dollars = FactsBuilder::halfYear()->person(1)->stay(1, 10, 'tenant', '2020-01-01')->owner(10, 5, '2015-01-01', currency: 'dollars')->build();
    $alternative = FactsBuilder::halfYear()->person(1)->stay(1, 10, 'tenant', '2020-01-01')->owner(10, 5, '2015-01-01', currency: 'alternative')->build();
    $calc = ovCalculator(['altCurrencyName' => null]);

    expect(ovLot($calc->overview($dollars), 10)->payerCurrency)->toBe('Dollars');
    expect(fn () => $calc->overview($alternative))
        ->toThrow(MissingPolicySetting::class, "No policy setting 'wh.alt_currency_name' in force on 2026-07-01.");
});

it('spends an owner\'s spare hours once: on the household offset, not again on their vacant lot (#197)', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(2)
        ->stay(1, 20, 'owner', '2020-01-01')
        ->stay(2, 20, 'owner', '2020-01-01')
        ->owner(20, 1, '2020-01-01')
        ->lot(10)->owner(10, 1, '2020-01-01')
        ->done(1, 40)->done(2, 8)->build();

    foreach ([false, true] as $offset) {
        $o = ovCalculator(['householdOffset' => $offset])->overview($f);
        $t = $o->totals();

        expect([$t['owed'], $t['done'], $t['short']])->toBe([72.0, 48.0, 24.0])
            ->and(round($t['owed'] - $t['done'], 2))->toBe($t['short']);
    }

    $o = ovCalculator(['householdOffset' => true])->overview($f);
    foreach ($o->lots as $line) {
        expect(round($line->owed - $line->done, 2))->toBe($line->short);
    }
    expect(ovLot($o, 10)->short)->toBe(24.0)
        ->and(ovLot($o, 20)->short)->toBe(0.0);
});

it('counts the hours of a housemate who owes nothing towards the household when hours are shared (#197)', function (string $how) {
    $f = FactsBuilder::halfYear()->person(1)->person(2)
        ->stay(1, 20, $how === 'role' ? 'house_sitter' : 'owner', '2020-01-01')
        ->stay(2, 20, 'owner', '2020-01-01')
        ->owner(20, 2, '2020-01-01')
        ->done(1, 10)->done(2, 14);
    if ($how === 'exempt') {
        $f->exemption(1, '2020-01-01', null, 1.0, 'GM 1/2020');
    }
    $f = $f->build();

    $on = ovLot(ovCalculator(['householdOffset' => true])->overview($f), 20);
    $off = ovLot(ovCalculator()->overview($f), 20);

    expect([$on->owed, $on->done, $on->short])->toBe([24.0, 24.0, 0.0])
        ->and(ovPeople($on, 1)[0]->done)->toBe(10.0)
        ->and($off->short)->toBe(10.0)
        ->and(ovPeople($off, 1)[0]->done)->toBe(0.0);
})->with(['exempt', 'role']);

it('spends the spare hours of an exempt owner of a vacant lot once (#197)', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(2)
        ->stay(1, 20, 'owner', '2020-01-01')
        ->stay(2, 20, 'owner', '2020-01-01')
        ->owner(20, 2, '2020-01-01')
        ->lot(10)->owner(10, 1, '2020-01-01')
        ->exemption(1, '2020-01-01', null, 1.0, 'GM 1/2020')
        ->done(1, 30)->done(2, 14)->build();

    $o = ovCalculator(['householdOffset' => true])->overview($f);
    $t = $o->totals();

    // 10 of person 1's 30 hours cover person 2; the other 20 go to the vacant lot's 24.
    expect(ovLot($o, 20)->short)->toBe(0.0)
        ->and([ovLot($o, 10)->owed, ovLot($o, 10)->done, ovLot($o, 10)->short])->toBe([24.0, 20.0, 4.0])
        ->and([$t['owed'], $t['done'], $t['short']])->toBe([48.0, 44.0, 4.0]);
});

it('covers a housemate first from spare hours that cannot go to a vacant lot, then from the owner\'s (#328)', function () {
    // A (1) done 40 owns vacant lot 10, B (2) done 8, C (3) done 30; 24 owed each. B's 16 short
    // take C's 6 first, then 10 of A's 16; A's other 6 go to lot 10.
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)
        ->stay(1, 20, 'owner', '2020-01-01')
        ->stay(2, 20, 'owner', '2020-01-01')
        ->stay(3, 20, 'owner', '2020-01-01')
        ->owner(20, 1, '2020-01-01')
        ->lot(10)->owner(10, 1, '2020-01-01')
        ->done(1, 40)->done(2, 8)->done(3, 30)->build();

    $o = ovCalculator(['householdOffset' => true])->overview($f);

    expect(ovLot($o, 20)->short)->toBe(0.0)
        ->and([ovLot($o, 10)->owed, ovLot($o, 10)->done, ovLot($o, 10)->short])->toBe([24.0, 6.0, 18.0]);
});

it('lends between housemates as before when nobody owns a vacant lot (#328)', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)
        ->stay(1, 20, 'owner', '2020-01-01')
        ->stay(2, 20, 'owner', '2020-01-01')
        ->stay(3, 20, 'owner', '2020-01-01')
        ->owner(20, 1, '2020-01-01')
        ->done(1, 40)->done(2, 8)->done(3, 30)->build();

    $o = ovCalculator(['householdOffset' => true])->overview($f);
    $t = $o->totals();

    expect([ovLot($o, 20)->owed, ovLot($o, 20)->done, ovLot($o, 20)->short])->toBe([72.0, 78.0, 0.0])
        ->and([$t['owed'], $t['done'], $t['short']])->toBe([72.0, 78.0, 0.0]);
});

it('lends from two owners of vacant lots in one household so the most goes to their lots (#328)', function (float $doneD, array $lot10, array $lot11) {
    // A (1) owns vacant lot 10 and D (4) vacant lot 11; B (2) is 16 short, C (3) has 6 spare.
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)->person(4)
        ->stay(1, 20, 'owner', '2020-01-01')
        ->stay(2, 20, 'owner', '2020-01-01')
        ->stay(3, 20, 'owner', '2020-01-01')
        ->stay(4, 20, 'owner', '2020-01-01')
        ->owner(20, 1, '2020-01-01')
        ->lot(10)->owner(10, 1, '2020-01-01')
        ->lot(11)->owner(11, 4, '2020-01-01')
        ->done(1, 40)->done(2, 8)->done(3, 30)->done(4, $doneD)->build();

    $o = ovCalculator(['householdOffset' => true])->overview($f);

    expect(ovLot($o, 20)->short)->toBe(0.0)
        ->and([ovLot($o, 10)->done, ovLot($o, 10)->short])->toBe($lot10)
        ->and([ovLot($o, 11)->done, ovLot($o, 11)->short])->toBe($lot11);
})->with([
    // D's 36 spare cover lot 11's 24, so D's other 12 lend with C's 6: C 5.33, D 10.67; A lends nothing.
    'one owner\'s lot already covered' => [60.0, [16.0, 8.0], [24.0, 0.0]],
    // D's 6 spare can all go to lot 11: C's 6 first, then 10 from A (7.27) and D (2.73) by their spare.
    'both owners short on their lots' => [30.0, [8.73, 15.27], [3.27, 20.73]],
]);

it('lends exactly what covered a housemate, the leftover hundredth to the last lender (#328)', function () {
    // Person 2 is 1.00 short; persons 1, 3 and 4 each have 2 spare and own a vacant lot.
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)->person(4)
        ->stay(1, 20, 'owner', '2020-01-01')
        ->stay(2, 20, 'owner', '2020-01-01')
        ->stay(3, 20, 'owner', '2020-01-01')
        ->stay(4, 20, 'owner', '2020-01-01')
        ->owner(20, 1, '2020-01-01')
        ->lot(11)->owner(11, 1, '2020-01-01')
        ->lot(13)->owner(13, 3, '2020-01-01')
        ->lot(14)->owner(14, 4, '2020-01-01')
        ->done(1, 26)->done(2, 23)->done(3, 26)->done(4, 26)->build();

    $o = ovCalculator(['householdOffset' => true])->overview($f);
    $vacantDone = array_map(fn (int $lot): float => ovLot($o, $lot)->done, [11, 13, 14]);

    expect($vacantDone)->toBe([1.67, 1.67, 1.66])
        ->and(round(array_sum($vacantDone), 2))->toBe(5.0);
});

it('counts the hours of someone who owes nothing on one lot only when they moved (#197)', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)
        ->stay(1, 20, 'house_sitter', '2020-01-01', '2026-09-30')
        ->stay(1, 30, 'house_sitter', '2026-10-01')
        ->stay(2, 20, 'owner', '2020-01-01')->owner(20, 2, '2020-01-01')
        ->stay(3, 30, 'owner', '2020-01-01')->owner(30, 3, '2020-01-01')
        ->done(1, 10)->done(2, 14)->done(3, 14)->build();

    $o = ovCalculator(['householdOffset' => true])->overview($f);

    expect(ovLot($o, 20)->short)->toBe(10.0)
        ->and(ovLot($o, 30)->short)->toBe(0.0);
});

it('splits a vacant lot\'s hours between a seller and a buyer by the days each owned it (#209)', function (string $billTo) {
    // Lot 10 stands empty all period; person 5 sells to person 6, who owns it from 1 October (92 days each).
    $f = FactsBuilder::halfYear()->person(5)->person(6)
        ->lot(10)->owner(10, 5, '2015-01-01', '2026-09-30')->owner(10, 6, '2026-10-01')
        ->build();
    $calc = ovCalculator(['billTo' => $billTo]);

    $o = $calc->overview($f);
    $line = ovLot($o, 10);
    $bills = array_map(fn ($s) => [$s->payer, $s->hours, $s->amount], $calc->shortfall($o));

    expect([$line->owed, $line->short, $line->amount])->toBe([24.0, 24.0, 600.0])
        ->and(ovPeople($line, 5)[0]->owed)->toBe(12.0)
        ->and(ovPeople($line, 6)[0]->owed)->toBe(12.0)
        ->and($calc->myHours($f, 5)->hours)->toBe(12.0)
        ->and($calc->myHours($f, 6)->hours)->toBe(12.0)
        ->and(ObligationWords::notes($calc->myHours($f, 5)->notes))->toBe(['owner of lot 10, without residents for 92 days'])
        ->and($calc->owesVacantLot($f, 5, 10))->toBeTrue()
        ->and($bills)->toEqualCanonicalizing([['Person 5', 12.0, 300.0], ['Person 6', 12.0, 300.0]])
        ->and(array_sum(array_column($bills, 2)))->toBe($line->amount);
})->with(['lot_owner', 'household', 'person']);

it('lets the days a vacant lot has no owner fall on nobody (#209)', function () {
    $f = FactsBuilder::halfYear()->person(5)
        ->lot(10)->owner(10, 5, '2015-01-01', '2026-09-30')
        ->build();
    $calc = ovCalculator();

    $o = $calc->overview($f);
    $line = ovLot($o, 10);

    expect([$line->owed, $line->short, $line->amount])->toBe([12.0, 12.0, 300.0])
        ->and($line->mode)->toBe(BillMode::NoOwner)
        ->and($calc->myHours($f, 5)->hours)->toBe(12.0)
        ->and(array_map(fn ($s) => [$s->payer, $s->hours, $s->amount], $calc->shortfall($o)))->toBe([['Person 5', 12.0, 300.0]]);
});

it('counts only the vacant days each owner held the lot, rounding each share as a period share (#209)', function () {
    // A tenant lives there in July and August; the lot is empty for the 122 days after. Person 5
    // owns it to 31 October (61 empty days), person 6 from 1 November (61).
    $f = FactsBuilder::halfYear()->person(1)->person(5)->person(6)
        ->stay(1, 10, 'tenant', '2020-01-01', '2026-08-31')
        ->owner(10, 5, '2015-01-01', '2026-10-31')->owner(10, 6, '2026-11-01')
        ->done(1, 24)->build();
    $calc = ovCalculator();

    $line = ovLot($calc->overview($f), 10);

    expect(ovPeople($line, 5)[0]->owed)->toBe(7.96)
        ->and(ovPeople($line, 6)[0]->owed)->toBe(7.96)
        ->and(ObligationWords::notes(ovPeople($line, 5)[0]->notes))->toBe(['owner – lot without residents for 61 days'])
        ->and($calc->myHours($f, 5)->hours)->toBe(7.96);
});

it('applies wh.vacant_lot_owners_owing to the owners of each day (#209)', function (string $owing, array $expected) {
    // Person 5 owns lot 10 all period; person 6 joins on 1 October and receives the invoice.
    $f = FactsBuilder::halfYear()->person(5)->person(6)
        ->lot(10)->owner(10, 5, '2015-01-01', receivesInvoice: false)->owner(10, 6, '2026-10-01', receivesInvoice: true)
        ->build();
    $calc = ovCalculator(['vacantLotOwnersOwing' => $owing]);

    expect([$calc->myHours($f, 5)->hours, $calc->myHours($f, 6)->hours])->toBe($expected);
})->with([
    'one' => ['one', [12.0, 12.0]],
    'each' => ['each', [24.0, 12.0]],
]);

it('gives each line a bill mode to branch on, apart from the words shown (#205)', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(5)->stay(1, 10, 'tenant', '2020-01-01')->owner(10, 5, '2015-01-01')->build();

    $owner = ovLot(ovCalculator()->overview($f), 10);
    $person = ovLot(ovCalculator(['billTo' => 'person'])->overview($f), 10);
    $household = ovLot(ovCalculator(['billTo' => 'household'])->overview($f), 10);
    $nobody = ovLot(ovCalculator()->overview(FactsBuilder::halfYear()->person(1)->stay(1, 10, 'tenant', '2020-01-01')->build()), 10);

    expect([$owner->mode, $owner->payerName, $owner->billTo])->toBe([BillMode::Payer, 'Person 5', 'Person 5'])
        ->and([$person->mode, $person->payerName, $person->billTo])->toBe([BillMode::EachPerson, null, 'each person'])
        ->and([$household->mode, $household->billTo])->toBe([BillMode::EachHousehold, 'each household'])
        ->and([$nobody->mode, $nobody->payerName, $nobody->billTo])->toBe([BillMode::NoOwner, null, 'no owner recorded']);
});

it('invoices what the shortfall list bills, to the cent, when the rate has cents (#206)', function (string $billTo) {
    // Each of two people is 0.5 h short at $0.33: each bill is $0.165, so $0.17, and the lot $0.34, not 1 h × $0.33.
    $f = FactsBuilder::halfYear()->person(1, 'Ada Lane')->person(2, 'Bo Reed')
        ->stay(1, 10, 'owner', '2020-01-01')
        ->stay(2, 10, 'tenant', '2020-01-01', null, 99)
        ->owner(10, 1, '2020-01-01')
        ->done(1, 23.5)->done(2, 23.5)->build();
    $calc = ovCalculator(['billTo' => $billTo, 'ratePerHour' => 0.33]);

    $o = $calc->overview($f);
    $lines = $calc->shortfall($o);

    expect(array_map(fn ($l) => [$l->hours, $l->amount], $lines))->toBe([[0.5, 0.17], [0.5, 0.17]])
        ->and(ovLot($o, 10)->short)->toBe(1.0)
        ->and(ovLot($o, 10)->amount)->toBe(0.34)
        ->and($o->totals()['amount'])->toBe(0.34);
})->with(['person', 'household']);
