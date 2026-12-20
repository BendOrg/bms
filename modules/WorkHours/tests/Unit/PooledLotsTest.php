<?php

use Modules\WorkHours\Obligations\LotLine;
use Modules\WorkHours\Obligations\Note;
use Modules\WorkHours\Obligations\NoteKind;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodOverview;
use Modules\WorkHours\Obligations\ShortfallKind;
use Modules\WorkHours\Obligations\ShortfallLine;
use Modules\WorkHours\tests\Unit\FactsBuilder;

/*
 * An organisation with the deal (#408) pays, under wh.org_billing = shortfall, for all its lots' hours owed
 * less all their hours done, never below zero, spread back over the lots in proportion to each lot's own
 * short (#411). 48 h a period, the normal rate $30 and the organisation's $40, the household offset on.
 */

/** @param  array<string, mixed>  $overrides */
function plCalculator(array $overrides = []): ObligationCalculator
{
    return new ObligationCalculator(FactsBuilder::rules(array_merge([
        'hoursPerPeriod' => 48.0,
        'ratePerHour' => 30.0,
        'orgRate' => 40.0,
        'orgBilling' => 'shortfall',
        'householdOffset' => true,
    ], $overrides)));
}

/**
 * Organisation 100 owns lots 3, 4 and 6 all along; persons 1, 2 and 3 live on them, one each, all period.
 */
function plOrgLots(float $done3, float $done4, float $done6, bool $pools = true): FactsBuilder
{
    $b = FactsBuilder::halfYear()->person(1)->person(2)->person(3)
        ->stay(1, 3, 'tenant', '2020-01-01')
        ->stay(2, 4, 'tenant', '2020-01-01')
        ->stay(3, 6, 'tenant', '2020-01-01')
        ->owner(3, 100, '2010-01-01', null, true)
        ->owner(4, 100, '2010-01-01', null, true)
        ->owner(6, 100, '2010-01-01', null, true)
        ->done(1, $done3)->done(2, $done4)->done(3, $done6);

    return $pools ? $b->pools(100, '2026-07-01') : $b;
}

function plLot(PeriodOverview $o, int $lotId): LotLine
{
    foreach ($o->lots as $line) {
        if ($line->lot->id === $lotId) {
            return $line;
        }
    }
    throw new RuntimeException("No line for lot {$lotId}");
}

function plNote(LotLine $line, NoteKind $kind): ?Note
{
    foreach ($line->notes as $note) {
        if ($note->kind === $kind) {
            return $note;
        }
    }

    return null;
}

/**
 * @param  list<ShortfallLine>  $lines
 * @return list<ShortfallLine>
 */
function plShortfallFor(array $lines, string $lotNo): array
{
    return array_values(array_filter($lines, fn (ShortfallLine $l): bool => $l->lotNo === $lotNo));
}

it('bills each lot for its own short without the deal', function () {
    $o = plCalculator()->overview(plOrgLots(58, 38, 44, pools: false)->build());

    expect([plLot($o, 3)->short, plLot($o, 4)->short, plLot($o, 6)->short])->toBe([0.0, 10.0, 4.0])
        ->and([plLot($o, 3)->amount, plLot($o, 4)->amount, plLot($o, 6)->amount])->toBe([0.0, 400.0, 160.0])
        ->and([plLot($o, 3)->pooled, plLot($o, 4)->pooled, plLot($o, 6)->pooled])->toBe([false, false, false]);
});

it('bills the pooled shortfall spread over the short lots in proportion to their own short', function () {
    // Owed 144, done 140: 4 h short in all; lot 4 carries 4 × 10/14 and lot 6 4 × 4/14.
    $o = plCalculator()->overview(plOrgLots(58, 38, 44)->build());

    expect([plLot($o, 3)->short, plLot($o, 4)->short, plLot($o, 6)->short])->toBe([0.0, 2.86, 1.14])
        ->and([plLot($o, 3)->amount, plLot($o, 4)->amount, plLot($o, 6)->amount])->toBe([0.0, 114.4, 45.6])
        ->and([plLot($o, 3)->pooled, plLot($o, 4)->pooled, plLot($o, 6)->pooled])->toBe([true, true, true])
        ->and($o->totals()['short'])->toBe(4.0)
        ->and($o->totals()['amount'])->toBe(160.0);

    // The people's own lines keep their unpooled figures.
    expect(plLot($o, 4)->people[0]->short)->toBe(10.0)
        ->and(plLot($o, 4)->people[0]->billed)->toBe(10.0)
        ->and(plLot($o, 6)->people[0]->billed)->toBe(4.0);
});

it('bills nothing when the pool is not short', function () {
    $calc = plCalculator();
    $o = $calc->overview(plOrgLots(58, 38, 52)->build());

    foreach ([3, 4, 6] as $lot) {
        expect(plLot($o, $lot)->short)->toBe(0.0)
            ->and(plLot($o, $lot)->amount)->toBe(0.0)
            ->and(plLot($o, $lot)->pooled)->toBeTrue();
    }
    expect($calc->shortfall($o))->toBe([]);
});

it('spreads the design example: 12 h in all, 8.57 and 3.43', function () {
    $o = plCalculator()->overview(plOrgLots(50, 38, 44)->build());

    expect([plLot($o, 3)->short, plLot($o, 4)->short, plLot($o, 6)->short])->toBe([0.0, 8.57, 3.43])
        ->and([plLot($o, 4)->amount, plLot($o, 6)->amount])->toBe([342.8, 137.2]);
});

it('puts the leftover hundredth on the short lot with the lowest lot id', function () {
    // Lots 3, 4 and 6 each 1 h short, lot 7 2 h over: 1 h short in all, a third each, 0.33 three times.
    $f = plOrgLots(47, 47, 47)->person(4)->stay(4, 7, 'tenant', '2020-01-01')->owner(7, 100, '2010-01-01', null, true)->done(4, 50);
    $o = plCalculator()->overview($f->build());

    expect([plLot($o, 3)->short, plLot($o, 4)->short, plLot($o, 6)->short, plLot($o, 7)->short])->toBe([0.34, 0.33, 0.33, 0.0]);
});

it('changes nothing under all_hours, residents and none', function (string $orgBilling) {
    $calc = plCalculator(['orgBilling' => $orgBilling]);

    expect($calc->overview(plOrgLots(58, 38, 44)->build()))->toEqual($calc->overview(plOrgLots(58, 38, 44, pools: false)->build()))
        ->and($calc->shortfall($calc->overview(plOrgLots(58, 38, 44)->build())))->toEqual($calc->shortfall($calc->overview(plOrgLots(58, 38, 44, pools: false)->build())));
})->with(['all_hours', 'residents', 'none']);

it('changes nothing for a person\'s own hours', function () {
    $calc = plCalculator();
    foreach ([1, 2, 3] as $person) {
        expect($calc->myHours(plOrgLots(58, 38, 44)->build(), $person))->toEqual($calc->myHours(plOrgLots(58, 38, 44, pools: false)->build(), $person));
    }
});

it('keeps the pools of two organisations apart', function () {
    // Organisation 100: lots 3 (58) and 4 (38), not short together. Organisation 200: lots 6 (44) and 7 (46), 6 h short.
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)->person(4)
        ->stay(1, 3, 'tenant', '2020-01-01')->stay(2, 4, 'tenant', '2020-01-01')
        ->stay(3, 6, 'tenant', '2020-01-01')->stay(4, 7, 'tenant', '2020-01-01')
        ->owner(3, 100, '2010-01-01', null, true)->owner(4, 100, '2010-01-01', null, true)
        ->owner(6, 200, '2010-01-01', null, true)->owner(7, 200, '2010-01-01', null, true)
        ->done(1, 58)->done(2, 38)->done(3, 44)->done(4, 46)
        ->pools(100, '2026-07-01')->pools(200, '2026-07-01');
    $o = plCalculator()->overview($f->build());

    expect([plLot($o, 3)->short, plLot($o, 4)->short, plLot($o, 6)->short, plLot($o, 7)->short])->toBe([0.0, 0.0, 4.0, 2.0])
        ->and(plNote(plLot($o, 4), NoteKind::OrganisationPooled)?->words())->toBe('Pooled under the organisation\'s deal (from 1 July 2026): lots 3 and 4 owed 96 h and did 96 h, 0 h short in all; this lot carries 0 h.')
        ->and(plNote(plLot($o, 7), NoteKind::OrganisationPooled)?->words())->toBe('Pooled under the organisation\'s deal (from 1 July 2026): lots 6 and 7 owed 96 h and did 90 h, 6 h short in all; this lot carries 2 h.');
});

it('pools a lot the organisation bought during the period, and an owner who sold it keeps their own vacant-day bill', function () {
    // Lot 6 belonged to person 50 until 30 September and stood empty; the organisation owns it from 1 October,
    // when person 3 moves in: they owe 24 h and do 20. Person 50 owes 12 h × 92/184 = 6 h for the empty days.
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)->person(50)
        ->stay(1, 3, 'tenant', '2020-01-01')->stay(2, 4, 'tenant', '2020-01-01')->stay(3, 6, 'tenant', '2026-10-01')
        ->owner(3, 100, '2010-01-01', null, true)->owner(4, 100, '2010-01-01', null, true)
        ->owner(6, 50, '2010-01-01', '2026-09-30')->owner(6, 100, '2026-10-01', null, true)
        ->done(1, 58)->done(2, 38)->done(3, 20)
        ->pools(100, '2026-07-01');
    $calc = plCalculator();
    $o = $calc->overview($f->build());

    // Owed 48 + 48 + 24 = 120, done 58 + 38 + 20 = 116: 4 h short, lot 4 carries 4 × 10/14, lot 6 4 × 4/14.
    expect(plLot($o, 6)->pooled)->toBeTrue()
        ->and(plLot($o, 4)->short)->toBe(2.86)
        ->and(plLot($o, 6)->short)->toBe(7.14)
        ->and(plLot($o, 6)->amount)->toBe(225.6);

    $lines = $calc->shortfall($o);
    $lot6 = plShortfallFor($lines, '6');
    expect($lot6)->toHaveCount(2)
        ->and([$lot6[0]->payer, $lot6[0]->hours, $lot6[0]->amount, $lot6[0]->reason->kind])->toBe(['Person 50', 6.0, 180.0, ShortfallKind::HoursShort])
        ->and([$lot6[1]->payer, $lot6[1]->hours, $lot6[1]->amount, $lot6[1]->reason->kind])->toBe(['Organisation 100', 1.14, 45.6, ShortfallKind::PooledShort]);
});

it('leaves out of the pool a lot the organisation sold during the period', function () {
    // Lot 4 passes to person 60 on 1 October, who receives its invoice: it is not the organisation's to pool.
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)
        ->stay(1, 3, 'tenant', '2020-01-01')->stay(2, 4, 'tenant', '2020-01-01')->stay(3, 6, 'tenant', '2020-01-01')
        ->owner(3, 100, '2010-01-01', null, true)->owner(4, 100, '2010-01-01', '2026-09-30', true)->owner(4, 60, '2026-10-01')
        ->owner(6, 100, '2010-01-01', null, true)
        ->done(1, 58)->done(2, 38)->done(3, 44)
        ->pools(100, '2026-07-01');
    $o = plCalculator()->overview($f->build());

    // Lots 3 and 6: owed 96, done 102, not short. Lot 4 is billed to person 60 for its own 10 h.
    expect(plLot($o, 4)->pooled)->toBeFalse()
        ->and(plLot($o, 4)->short)->toBe(10.0)
        ->and(plLot($o, 4)->amount)->toBe(300.0)
        ->and([plLot($o, 3)->pooled, plLot($o, 6)->pooled])->toBe([true, true])
        ->and(plLot($o, 6)->short)->toBe(0.0)
        ->and(plLot($o, 6)->amount)->toBe(0.0);
});

it('does not count again the hours a resident spent on a vacant lot of their own', function () {
    // Person 1 does 62 h: 48 on lot 3, and 12 of the 14 to spare cover their own empty lot 9 (12 h owed).
    // The pool counts 50 of them: owed 144, done 50 + 38 + 44 = 132, 12 h short (not 8).
    $f = plOrgLots(62, 38, 44)->owner(9, 1, '2015-01-01')->lot(9);
    $o = plCalculator()->overview($f->build());

    expect(plLot($o, 9)->short)->toBe(0.0)
        ->and([plLot($o, 4)->short, plLot($o, 6)->short])->toBe([8.57, 3.43]);
});

it('counts a mover between two of the organisation\'s lots once', function () {
    // Person 2 lives on lot 4 until 30 September, then on lot 6: 24 h owed and 19 done on each.
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)
        ->stay(1, 3, 'tenant', '2020-01-01')
        ->stay(2, 4, 'tenant', '2020-01-01', '2026-09-30')->stay(2, 6, 'tenant', '2026-10-01')
        ->stay(3, 6, 'tenant', '2020-01-01')
        ->owner(3, 100, '2010-01-01', null, true)->owner(4, 100, '2010-01-01', null, true)->owner(6, 100, '2010-01-01', null, true)
        ->done(1, 58)->done(2, 38)->done(3, 44)
        ->pools(100, '2026-07-01');
    $o = plCalculator()->overview($f->build());

    // Lot 4 is 5 h short on its own, lot 6 9 h; pooled 4 h: 4 × 5/14 and 4 × 9/14.
    expect([plLot($o, 4)->short, plLot($o, 6)->short])->toBe([1.43, 2.57])
        ->and(plNote(plLot($o, 6), NoteKind::OrganisationPooled)?->words())
        ->toBe('Pooled under the organisation\'s deal (from 1 July 2026): lots 3, 4 and 6 owed 144 h and did 140 h, 4 h short in all; this lot carries 2.57 h.');
});

it('bills nothing and lists no shortfall when billing is off', function () {
    $calc = plCalculator(['billingOn' => false, 'orgPassOn' => 'worked']);
    $o = $calc->overview(plOrgLots(58, 38, 44)->build());

    expect([plLot($o, 4)->short, plLot($o, 6)->short])->toBe([2.86, 1.14])
        ->and([plLot($o, 3)->amount, plLot($o, 4)->amount, plLot($o, 6)->amount])->toBe([0.0, 0.0, 0.0])
        ->and([plLot($o, 3)->passOn, plLot($o, 4)->passOn, plLot($o, 6)->passOn])->toBe([0.0, 0.0, 0.0])
        ->and($calc->shortfall($o))->toBe([]);
});

it('passes on the value of the hours that counted on each lot', function () {
    $o = plCalculator(['orgPassOn' => 'worked', 'orgPassOnTo' => 'BENCH'])->overview(plOrgLots(58, 38, 44)->build());

    // 48, 45.14 and 46.86 h at $40: 140 h together.
    expect([plLot($o, 3)->passOn, plLot($o, 4)->passOn, plLot($o, 6)->passOn])->toBe([1920.0, 1805.6, 1874.4])
        ->and(round(plLot($o, 3)->passOn + plLot($o, 4)->passOn + plLot($o, 6)->passOn, 2))->toBe(5600.0)
        ->and(plNote(plLot($o, 4), NoteKind::PassOn)?->words())->toBe('pass on $1,805.60 to BENCH');
});

it('passes on what each lot is billed when the pass-on is what was received', function () {
    $o = plCalculator(['orgPassOn' => 'received', 'orgPassOnTo' => 'BENCH'])->overview(plOrgLots(58, 38, 44)->build());

    expect([plLot($o, 3)->passOn, plLot($o, 4)->passOn, plLot($o, 6)->passOn])->toBe([0.0, 114.4, 45.6]);
});

it('bills each pooled lot\'s share on the shortfall list, saying it was pooled', function () {
    $calc = plCalculator();
    $lines = $calc->shortfall($calc->overview(plOrgLots(58, 38, 44)->build()));

    expect($lines)->toHaveCount(2)
        ->and([$lines[0]->payer, $lines[0]->lotNo, $lines[0]->hours, $lines[0]->amount])->toBe(['Organisation 100', '4', 2.86, 114.4])
        ->and([$lines[1]->payer, $lines[1]->lotNo, $lines[1]->hours, $lines[1]->amount])->toBe(['Organisation 100', '6', 1.14, 45.6])
        ->and($lines[0]->reason->kind)->toBe(ShortfallKind::PooledShort)
        ->and($lines[0]->reason->lotNos)->toBe(['3', '4', '6'])
        ->and($lines[0]->description)->toBe('work hours short, Jul 2026 – Dec 2026, pooled with lots 3, 4 and 6 under the organisation\'s deal');
});

it('says on each pooled lot what was pooled', function () {
    $f = FactsBuilder::period('2027-01-01', '2027-06-30')->person(1)->person(2)->person(3)
        ->stay(1, 3, 'tenant', '2020-01-01')->stay(2, 4, 'tenant', '2020-01-01')->stay(3, 6, 'tenant', '2020-01-01')
        ->owner(3, 100, '2010-01-01', null, true)->owner(4, 100, '2010-01-01', null, true)->owner(6, 100, '2010-01-01', null, true)
        ->done(1, 58)->done(2, 38)->done(3, 44)
        ->pools(100, '2027-01-01');
    $o = plCalculator()->overview($f->build());
    $note = plNote(plLot($o, 4), NoteKind::OrganisationPooled);

    expect(NoteKind::OrganisationPooled->value)->toBe('organisation_pooled')
        ->and(ShortfallKind::PooledShort->value)->toBe('pooled_short')
        ->and($note?->words())->toBe('Pooled under the organisation\'s deal (from 1 January 2027): lots 3, 4 and 6 owed 144 h and did 140 h, 4 h short in all; this lot carries 2.86 h.')
        ->and(plNote(plLot($o, 3), NoteKind::OrganisationPooled)?->words())->toEndWith('this lot carries 0 h.');
});

it('counts the hours of a resident who owes nothing, with the household offset off too', function (bool $offset) {
    // Person 5 lives on lot 4, exempt all period, and works 10 h. Owed 144, done 50 + 38 + 44 + 10 = 142:
    // 2 h short, lot 4 carries 2 × 10/14 and lot 6 2 × 4/14.
    $f = plOrgLots(50, 38, 44)->person(5)->stay(5, 4, 'tenant', '2020-01-01', null, 5)
        ->exemption(5, '2020-01-01', null, 1.0, 'Made-up minute')->done(5, 10);
    $calc = plCalculator(['householdOffset' => $offset]);
    $o = $calc->overview($f->build());

    expect([plLot($o, 4)->short, plLot($o, 6)->short])->toBe([1.43, 0.57])
        ->and(plNote(plLot($o, 4), NoteKind::OrganisationPooled)?->words())->toContain('owed 144 h and did 142 h')
        ->and($calc->myHours($f->build(), 5))->toEqual($calc->myHours(plOrgLots(50, 38, 44, pools: false)->person(5)->stay(5, 4, 'tenant', '2020-01-01', null, 5)
        ->exemption(5, '2020-01-01', null, 1.0, 'Made-up minute')->done(5, 10)->build(), 5));
})->with(['offset off' => false, 'offset on' => true]);

it('counts once the spare hours a resident spends on a vacant lot of their own inside the pool', function () {
    // Person 1 lives on lot 3 and has co-owned lot 6 since 2010; the organisation joins them as its owner
    // on 1 October and receives the invoice. Lot 6 stands empty until person 3 moves in on 1 October, so
    // person 1 owes 12 h × 92/184 = 6 h for it, and 6 of their 12 spare hours cover it. Owed
    // 48 + 48 + 24 + 6 = 126, done (60 − 6) + 38 + 20 + 6 = 118: 8 h short, lot 4 carries 8 × 10/14 and lot 6 8 × 4/14.
    $f = FactsBuilder::halfYear()->person(1)->person(2)->person(3)
        ->stay(1, 3, 'tenant', '2020-01-01')->stay(2, 4, 'tenant', '2020-01-01')->stay(3, 6, 'tenant', '2026-10-01')
        ->owner(3, 100, '2010-01-01', null, true)->owner(4, 100, '2010-01-01', null, true)
        ->owner(6, 1, '2010-01-01', null, false, false)->owner(6, 100, '2026-10-01', null, true)
        ->done(1, 60)->done(2, 38)->done(3, 20)
        ->pools(100, '2026-07-01');
    $o = plCalculator()->overview($f->build());

    $vacant = array_values(array_filter(plLot($o, 6)->people, fn ($p): bool => $p->vacantOwner));
    expect($vacant)->toHaveCount(1)
        ->and([$vacant[0]->personId, $vacant[0]->owed, $vacant[0]->done])->toBe([1, 6.0, 6.0])
        ->and([plLot($o, 3)->short, plLot($o, 4)->short, plLot($o, 6)->short])->toBe([0.0, 5.71, 2.29])
        ->and(plNote(plLot($o, 6), NoteKind::OrganisationPooled)?->words())->toContain('owed 126 h and did 118 h, 8 h short in all');
});

it('spreads a tiny pool so the shares add up to it exactly', function () {
    // Lots 3, 4, 6 and 7 each 1 h short, lot 8 3.98 h over: 0.02 h short in all. A quarter each rounds to
    // 0.01, four times 0.01 is 0.04, and no short lot can take the 0.02 too many on its own: the largest
    // shares give it back a hundredth at a time, the lowest lot ids first.
    $f = plOrgLots(47, 47, 47)->person(4)->person(5)
        ->stay(4, 7, 'tenant', '2020-01-01')->stay(5, 8, 'tenant', '2020-01-01')
        ->owner(7, 100, '2010-01-01', null, true)->owner(8, 100, '2010-01-01', null, true)
        ->done(4, 47)->done(5, 51.98);
    $o = plCalculator()->overview($f->build());
    $shares = array_map(fn (int $lot): float => plLot($o, $lot)->short, [3, 4, 6, 7, 8]);

    expect(plNote(plLot($o, 3), NoteKind::OrganisationPooled)?->words())->toContain('0.02 h short in all')
        ->and(round(array_sum($shares), 2))->toBe(0.02)
        ->and(min($shares))->toBe(0.0)
        ->and($shares)->toBe([0.0, 0.0, 0.01, 0.01, 0.0]);
});
