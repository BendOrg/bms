<?php

use Carbon\CarbonImmutable;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\tests\Unit\FactsBuilder;

function rwinWindowWithCutoff(?int $cutoffDays): RecordingWindow
{
    return new RecordingWindow(
        fn (CarbonImmutable $date): Period => Period::containing($date, 6, [1, 7]),
        fn (Period $period) => FactsBuilder::rules(['cutoffDays' => $cutoffDays]),
    );
}

function rwinDay(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date)->startOfDay();
}

it('keeps the previous period open until the cut-off has passed', function () {
    expect(rwinWindowWithCutoff(30)->earliest(rwinDay('2027-01-20'))->toDateString())->toBe('2026-07-01')
        ->and(rwinWindowWithCutoff(30)->earliest(rwinDay('2027-01-30'))->toDateString())->toBe('2026-07-01');
});

it('closes the previous period once the cut-off has passed', function () {
    expect(rwinWindowWithCutoff(30)->earliest(rwinDay('2027-01-31'))->toDateString())->toBe('2027-01-01')
        ->and(rwinWindowWithCutoff(30)->earliest(rwinDay('2027-02-05'))->toDateString())->toBe('2027-01-01');
});

it('keeps the previous period open all period without a cut-off', function () {
    foreach (['2027-01-01', '2027-02-05', '2027-04-30', '2027-06-30'] as $today) {
        expect(rwinWindowWithCutoff(null)->earliest(rwinDay($today))->toDateString())->toBe('2026-07-01', $today);
    }
});

it('reads the cut-off of the previous period', function () {
    $window = new RecordingWindow(
        fn (CarbonImmutable $date): Period => Period::containing($date, 6, [1, 7]),
        fn (Period $period) => FactsBuilder::rules(['cutoffDays' => $period->key() === '2026-07-01' ? 10 : null]),
    );

    expect($window->earliest(rwinDay('2027-01-20'))->toDateString())->toBe('2027-01-01');
});

it('allows dates from the earliest up to today', function () {
    $window = rwinWindowWithCutoff(30);
    $today = rwinDay('2027-02-05');

    expect($window->allows(rwinDay('2027-01-01'), $today))->toBeTrue()
        ->and($window->allows(rwinDay('2027-02-05'), $today))->toBeTrue()
        ->and($window->allows(rwinDay('2026-12-31'), $today))->toBeFalse()
        ->and($window->allows(rwinDay('2027-02-06'), $today))->toBeFalse();
});
