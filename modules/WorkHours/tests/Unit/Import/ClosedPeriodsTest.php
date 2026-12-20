<?php

use Carbon\CarbonImmutable;
use Modules\WorkHours\Import\ClosedPeriods;
use Modules\WorkHours\Obligations\Period;

function closedHalfYear(string $start, string $end): Period
{
    return new Period(CarbonImmutable::parse($start), CarbonImmutable::parse($end));
}

/** @return list<Period> */
function closedNewPeriods(): array
{
    return [
        closedHalfYear('2016-07-01', '2016-12-31'),
        closedHalfYear('2017-01-01', '2017-06-30'),
        closedHalfYear('2017-07-01', '2017-12-31'),
    ];
}

it('marks a new period covered by closed old periods', function () {
    $old = [
        ['start' => '2016-07-01', 'end' => '2016-09-30', 'closed' => true],
        ['start' => '2016-10-01', 'end' => '2016-12-31', 'closed' => true],
        ['start' => '2017-01-01', 'end' => '2017-06-30', 'closed' => true],
    ];

    $marked = ClosedPeriods::toMark($old, closedNewPeriods());

    expect(array_map(fn (Period $p) => $p->key(), $marked))->toBe(['2016-07-01', '2017-01-01']);
});

it('leaves a new period with an open old period unmarked', function () {
    $old = [
        ['start' => '2016-07-01', 'end' => '2016-09-30', 'closed' => true],
        ['start' => '2016-10-01', 'end' => '2016-12-31', 'closed' => false],
        ['start' => '2017-01-01', 'end' => '2017-06-30', 'closed' => true],
        ['start' => '2017-07-01', 'end' => '2017-12-31', 'closed' => false],
    ];

    $marked = ClosedPeriods::toMark($old, closedNewPeriods());

    expect(array_map(fn (Period $p) => $p->key(), $marked))->toBe(['2017-01-01']);
});

it('lists an old period that spans two new periods as a misfit', function () {
    $old = [
        ['start' => '2016-07-01', 'end' => '2017-06-30', 'closed' => true],
        ['start' => '2017-07-01', 'end' => '2017-12-31', 'closed' => true],
    ];

    expect(ClosedPeriods::misfits($old, closedNewPeriods()))->toBe(['2016-07-01 to 2017-06-30'])
        ->and(array_map(fn (Period $p) => $p->key(), ClosedPeriods::toMark($old, closedNewPeriods())))
        ->toBe(['2016-07-01', '2017-01-01', '2017-07-01']);
});
