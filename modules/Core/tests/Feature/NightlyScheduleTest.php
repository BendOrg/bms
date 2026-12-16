<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/** The scheduled jobs that run once a night, keyed by command name. */
function nightlyEvents()
{
    return collect(app(Schedule::class)->events())
        ->filter(fn (Event $e) => $e->expression !== '* * * * *')
        ->keyBy(fn (Event $e) => preg_replace('/^.*artisan\'?\s+/', '', $e->command));
}

it('runs every nightly job outside the hours that daylight saving repeats or skips', function () {
    // In Australia/Sydney the clocks go from 02:00 to 03:00 in October and from 03:00 back to 02:00 in April.
    expect(config('app.timezone'))->toBe('Australia/Sydney');
    expect(nightlyEvents())->not->toBeEmpty();

    nightlyEvents()->each(function (Event $e, string $command) {
        [, $hour] = explode(' ', $e->expression);
        expect(ctype_digit($hour))->toBeTrue("{$command} must run at a fixed hour")
            ->and((int) $hour)->not->toBeIn([2, 3], "{$command} runs in the daylight-saving hours");
    });
});

it('never lets a nightly job overlap itself, and never holds its lock into the next night', function () {
    nightlyEvents()->each(function (Event $e, string $command) {
        expect($e->withoutOverlapping)->toBeTrue("{$command} has no withoutOverlapping()")
            ->and($e->expiresAt)->toBeLessThanOrEqual(120);
    });
});

it('runs the nightly jobs at their times', function () {
    expect(nightlyEvents()->map(fn (Event $e) => $e->expression)->all())->toMatchArray([
        'wh:mint-periods' => '15 0 * * *',
        'register:leavers' => '10 1 * * *',
        'core:finish-removals' => '30 1 * * *',
        'bms:backup' => '30 4 * * *',
    ]);
});
