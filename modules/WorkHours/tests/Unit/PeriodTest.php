<?php

use Carbon\CarbonImmutable;
use Modules\WorkHours\Obligations\Period;

function periodOn(string $date, int $months, array $starts): Period
{
    return Period::containing(CarbonImmutable::parse($date), $months, $starts);
}

it('finds the half-year a date falls in', function () {
    $p = periodOn('2026-09-15', 6, [1, 7]);

    expect($p->start->toDateString())->toBe('2026-07-01')
        ->and($p->end->toDateString())->toBe('2026-12-31')
        ->and($p->days())->toBe(184)
        ->and($p->label())->toBe('Jul 2026 – Dec 2026')
        ->and($p->key())->toBe('2026-07-01');
});

it('finds the first half-year', function () {
    $p = periodOn('2026-02-01', 6, [1, 7]);

    expect($p->start->toDateString())->toBe('2026-01-01')
        ->and($p->end->toDateString())->toBe('2026-06-30');
});

it('puts the last day of the year and the first of the next in different periods', function () {
    expect(periodOn('2026-12-31', 6, [1, 7])->start->toDateString())->toBe('2026-07-01')
        ->and(periodOn('2027-01-01', 6, [1, 7])->start->toDateString())->toBe('2027-01-01');
});

it('counts a leap-year quarter', function () {
    $p = periodOn('2028-02-10', 3, [1, 4, 7, 10]);

    expect($p->start->toDateString())->toBe('2028-01-01')
        ->and($p->end->toDateString())->toBe('2028-03-31')
        ->and($p->days())->toBe(91);
});

it('knows which dates it contains', function () {
    $p = periodOn('2026-09-15', 6, [1, 7]);

    expect($p->contains(CarbonImmutable::parse('2026-07-01')))->toBeTrue()
        ->and($p->contains(CarbonImmutable::parse('2026-12-31')))->toBeTrue()
        ->and($p->contains(CarbonImmutable::parse('2027-01-01')))->toBeFalse()
        ->and($p->contains(CarbonImmutable::parse('2026-06-30')))->toBeFalse();
});

it('handles starts given out of order and periods that begin mid-year', function () {
    $p = periodOn('2026-02-10', 6, [7, 1]);
    expect($p->start->toDateString())->toBe('2026-01-01');

    $q = periodOn('2026-02-10', 6, [4, 10]);
    expect($q->start->toDateString())->toBe('2025-10-01')
        ->and($q->end->toDateString())->toBe('2026-03-31');
});
