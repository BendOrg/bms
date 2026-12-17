<?php

use Carbon\CarbonImmutable;
use Modules\WorkHours\Obligations\Days;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\ObligationWords;
use Modules\WorkHours\tests\Unit\FactsBuilder;

function owedHalfYear(): FactsBuilder
{
    return FactsBuilder::period('2026-07-01', '2026-12-31');
}

/**
 * @param  array<string, mixed>  $rules
 */
function owedCalculator(array $rules = []): ObligationCalculator
{
    return new ObligationCalculator(FactsBuilder::rules($rules));
}

/**
 * @return array{CarbonImmutable, CarbonImmutable}
 */
function owedRange2026(string $from, string $to): array
{
    return [CarbonImmutable::parse("2026-{$from}"), CarbonImmutable::parse("2026-{$to}")];
}

it('counts overlapping, separate and back-to-back days once', function () {
    expect(Days::union([owedRange2026('07-01', '07-10'), owedRange2026('07-05', '07-20')]))->toBe(20)
        ->and(Days::union([owedRange2026('07-01', '07-10'), owedRange2026('07-15', '07-20')]))->toBe(16)
        ->and(Days::union([owedRange2026('07-01', '07-10'), owedRange2026('07-11', '07-20')]))->toBe(20)
        ->and(Days::union([]))->toBe(0);
});

it('owes the full hours for a tenant all period', function () {
    $f = owedHalfYear()->person(1)->stay(1, 10, 'tenant', '2020-01-01')->build();

    $owed = owedCalculator()->owed($f, 1);

    expect($owed->hours)->toBe(24.0)
        ->and($owed->days)->toBe(184)
        ->and(ObligationWords::notes($owed->notes))->toBe([]);
});

it('owes for every day a person in an owing role lives there, whatever their age', function () {
    $f = owedHalfYear()->person(1)->stay(1, 10, 'family', '2008-10-20')->build();

    $owed = owedCalculator()->owed($f, 1);

    expect($owed->hours)->toBe(24.0)
        ->and($owed->days)->toBe(184)
        ->and(ObligationWords::notes($owed->notes))->toBe([]);
});

it('owes nothing for a child with a full exemption', function () {
    $f = owedHalfYear()->person(1)->stay(1, 10, 'family', '2015-03-01')
        ->exemption(1, '2026-07-01', null, 1.0, 'Child')->build();

    $owed = owedCalculator()->owed($f, 1);

    expect($owed->hours)->toBe(0.0)
        ->and(ObligationWords::notes($owed->notes))->toBe(['exempt (Child)']);
});

it('owes from the day a child exemption ends', function () {
    $f = owedHalfYear()->person(1)->stay(1, 10, 'family', '2015-03-01')
        ->exemption(1, '2026-07-01', '2026-09-30', 1.0, 'Child')->build();

    $owed = owedCalculator()->owed($f, 1);

    expect($owed->days)->toBe(184)
        ->and($owed->hours)->toBe(12.0)
        ->and(ObligationWords::notes($owed->notes))->toBe(['partly exempt (Child)']);
});

it('splits a mover between the lots', function () {
    $f = owedHalfYear()->person(1)
        ->stay(1, 10, 'tenant', '2026-01-01', '2026-09-30')
        ->stay(1, 20, 'tenant', '2026-10-01')
        ->build();
    $calc = owedCalculator();

    $onA = $calc->owed($f, 1, 10);

    expect($calc->owed($f, 1)->hours)->toBe(24.0)
        ->and($onA->hours)->toBe(12.0)
        ->and($onA->days)->toBe(92)
        ->and(ObligationWords::notes($onA->notes))->toBe(['part of the period (92 days)'])
        ->and($calc->owed($f, 1, 20)->hours)->toBe(12.0);
});

it('gives the leftover hundredth of a mover to the lot of their latest stay when the lots round down (#288)', function () {
    // 7, 8 and 169 days of 184 are 0.913, 1.043 and 22.043 hours: each rounds down, and the parts
    // would come to 23.99 of the 24.00 owed.
    $f = owedHalfYear()->person(1)
        ->stay(1, 10, 'tenant', '2026-01-01', '2026-07-07')
        ->stay(1, 20, 'tenant', '2026-07-08', '2026-07-15')
        ->stay(1, 30, 'tenant', '2026-07-16')
        ->build();
    $calc = owedCalculator();

    expect($calc->owed($f, 1)->hours)->toBe(24.0)
        ->and($calc->owed($f, 1, 10)->hours)->toBe(0.91)
        ->and($calc->owed($f, 1, 20)->hours)->toBe(1.04)
        ->and($calc->owed($f, 1, 30)->hours)->toBe(22.05);
});

it('takes the extra hundredth of a mover off the lot of their latest stay when the lots round up (#288)', function () {
    // 14, 16 and 154 days of 184 are 1.826, 2.087 and 20.087 hours: each rounds up, and the parts
    // would come to 24.01. The latest stay is on lot 10, though it is listed last.
    $f = owedHalfYear()->person(1)
        ->stay(1, 30, 'tenant', '2026-01-01', '2026-07-14')
        ->stay(1, 20, 'tenant', '2026-07-15', '2026-07-30')
        ->stay(1, 10, 'tenant', '2026-07-31')
        ->build();
    $calc = owedCalculator();

    expect($calc->owed($f, 1)->hours)->toBe(24.0)
        ->and($calc->owed($f, 1, 30)->hours)->toBe(1.83)
        ->and($calc->owed($f, 1, 20)->hours)->toBe(2.09)
        ->and($calc->owed($f, 1, 10)->hours)->toBe(20.08);
});

it('keeps the lots of a mover summing to their hours on the overview (#288)', function () {
    $f = owedHalfYear()->person(1)
        ->stay(1, 10, 'tenant', '2026-01-01', '2026-07-07')
        ->stay(1, 20, 'tenant', '2026-07-08', '2026-07-15')
        ->stay(1, 30, 'tenant', '2026-07-16')
        ->build();

    $owed = array_sum(array_map(fn ($line): float => $line->owed, owedCalculator()->overview($f)->lots));

    expect(round($owed, 2))->toBe(24.0);
});

it('gives the leftover hundredth of a mover\'s done hours to the lot of their latest stay, either way (#288)', function (float $done, array $perLot) {
    // Owed 0.91, 1.04 and 22.05 on lots 10, 20 and 30. Each lot's share of 1.04 h done rounds up
    // (0.04, 0.05, 0.96: 1.05 in all); each lot's share of 1.17 h rounds down (0.04, 0.05, 1.07: 1.16).
    $f = owedHalfYear()->person(1)
        ->stay(1, 10, 'tenant', '2026-01-01', '2026-07-07')
        ->stay(1, 20, 'tenant', '2026-07-08', '2026-07-15')
        ->stay(1, 30, 'tenant', '2026-07-16')
        ->done(1, $done)
        ->build();

    $byLot = [];
    foreach (owedCalculator()->overview($f)->lots as $line) {
        foreach ($line->people as $person) {
            $byLot[$line->lot->id] = $person->done;
        }
    }

    expect($byLot)->toBe($perLot)
        ->and(round(array_sum($byLot), 2))->toBe($done);
})->with([
    'rounding up' => [1.04, [10 => 0.04, 20 => 0.05, 30 => 0.95]],
    'rounding down' => [1.17, [10 => 0.04, 20 => 0.05, 30 => 1.08]],
]);

it('never gives a mover a negative figure on a lot; the leftover goes to the next-latest lot that owes (#329)', function () {
    // 12 days on lot 10 (1.565 h, rounds to 1.57), 58 on lot 20 (7.565 h, rounds to 7.57) and the rest
    // on lot 30 fully exempt: 70 days are 9.13 h, so the latest lot would take -0.01. Lot 20 takes it.
    $f = owedHalfYear()->person(1)
        ->stay(1, 10, 'tenant', '2026-01-01', '2026-07-12')
        ->stay(1, 20, 'tenant', '2026-07-13', '2026-09-08')
        ->stay(1, 30, 'tenant', '2026-09-09')
        ->exemption(1, '2026-09-09', null, 1.0, 'Medical')
        ->done(1, 1.0)
        ->build();
    $calc = owedCalculator();

    expect($calc->owed($f, 1)->hours)->toBe(9.13)
        ->and($calc->owed($f, 1, 10)->hours)->toBe(1.57)
        ->and($calc->owed($f, 1, 20)->hours)->toBe(7.56)
        ->and($calc->owed($f, 1, 30)->hours)->toBe(0.0);

    $owed = [];
    $done = [];
    foreach ($calc->overview($f)->lots as $line) {
        foreach ($line->people as $person) {
            $owed[$line->lot->id] = $person->owed;
            $done[$line->lot->id] = $person->done;
        }
    }
    expect(round(array_sum($owed), 2))->toBe(9.13)
        ->and(round(array_sum($done), 2))->toBe(1.0)
        ->and(min($owed))->toBeGreaterThanOrEqual(0.0)
        ->and(min($done))->toBeGreaterThanOrEqual(0.0)
        ->and($done[30])->toBe(0.0);
});

it('owes nothing for a house-sitter unless the rules say so', function () {
    $f = owedHalfYear()->person(1)->stay(1, 10, 'house_sitter', '2026-07-01')->build();

    $owed = owedCalculator()->owed($f, 1);

    expect($owed->hours)->toBe(0.0)
        ->and(ObligationWords::notes($owed->notes))->toBe(['staying temporarily (visitor or house-sitter) – no hours owed here'])
        ->and(owedCalculator(['rolesOwing' => ['owner', 'tenant', 'family', 'other', 'house_sitter']])->owed($f, 1)->hours)->toBe(24.0);
});

it('takes off exempt days', function () {
    $full = owedHalfYear()->person(1)->stay(1, 10, 'owner', '2020-01-01')
        ->exemption(1, '2026-03-03', null, 1.0, 'CC 3 Mar 2026')->build();
    $half = owedHalfYear()->person(1)->stay(1, 10, 'owner', '2020-01-01')
        ->exemption(1, '2026-03-03', null, 0.5, 'CC 3 Mar 2026')->build();

    $owedFull = owedCalculator()->owed($full, 1);
    $owedHalf = owedCalculator()->owed($half, 1);

    expect($owedFull->hours)->toBe(0.0)
        ->and(ObligationWords::notes($owedFull->notes))->toBe(['exempt (CC 3 Mar 2026)'])
        ->and($owedHalf->hours)->toBe(12.0)
        ->and(ObligationWords::notes($owedHalf->notes))->toBe(['partly exempt (CC 3 Mar 2026)']);
});

it('counts an exemption only on the days the person owes', function () {
    $f = owedHalfYear()->person(1)->stay(1, 10, 'owner', '2026-10-01')
        ->exemption(1, '2026-01-01', null, 0.5, 'CC 3 Mar 2026')->build();

    expect(owedCalculator()->owed($f, 1)->hours)->toBe(6.0);
});

it('takes the highest share on each day when exemptions overlap (#198)', function () {
    $f = owedHalfYear()->person(1)->stay(1, 10, 'owner', '2020-01-01')
        ->exemption(1, '2025-01-01', null, 0.5, 'CC standing half')
        ->exemption(1, '2026-07-01', '2026-09-30', 1.0, 'CC full Jul-Sep')->build();

    $owed = owedCalculator()->owed($f, 1);

    // 92 days fully exempt and 92 days half exempt out of 184: 24 × 46 / 184.
    expect($owed->hours)->toBe(6.0)
        ->and(ObligationWords::notes($owed->notes))->toBe(['partly exempt (CC standing half)', 'partly exempt (CC full Jul-Sep)']);
});

it('leaves out of the notes an exemption that a higher one covers on every day (#198)', function () {
    $f = owedHalfYear()->person(1)->stay(1, 10, 'owner', '2020-01-01')
        ->exemption(1, '2025-01-01', null, 0.5, 'CC standing half')
        ->exemption(1, '2026-01-01', null, 1.0, 'CC full')->build();

    $owed = owedCalculator()->owed($f, 1);

    expect($owed->hours)->toBe(0.0)
        ->and(ObligationWords::notes($owed->notes))->toBe(['exempt (CC full)']);
});
