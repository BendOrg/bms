<?php

namespace Modules\Core\Console;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Core\Modules\ModuleRegistry;

/**
 * How a module schedules its nightly jobs, from its own service provider's schedule() method:
 *
 *     protected function schedule(Schedule $schedule): void
 *     {
 *         NightlyJobs::add($schedule, self::KEY, 'wh:mint-periods', '00:15');
 *     }
 *
 * Times are Australia/Sydney (config/app.php). Keep them out of 02:00 to 03:59: when daylight saving ends
 * that hour happens twice and when it starts it is skipped, so a job there can run twice or not at its time.
 * Every nightly job must still be safe to run twice. The lock lasts two hours, so a run that dies never
 * blocks the next night. A failure mails bms.ops_email. A switched-off module's jobs do not run.
 *
 * The jobs and their times today: wh:mint-periods 00:15, queue:prune-failed 00:45, register:leavers 01:10,
 * register:remind-stays 01:20, core:finish-removals 01:30, bms:audit-check --record-only 01:50 (config bms.audit_check_at), bms:backup 04:30.
 */
final class NightlyJobs
{
    /** @param  string  $module  the key of a defined module, as its provider's KEY: a typo throws here (#137) */
    public static function add(Schedule $schedule, string $module, string $command, string $time): Event
    {
        app(ModuleRegistry::class)->mustHave($module, "The nightly job '{$command}'");

        return $schedule->command($command)
            ->dailyAt($time)
            ->when(fn () => app(ModuleRegistry::class)->isOn($module))
            ->withoutOverlapping(120)
            ->onFailure(ReportNightlyFailure::for($command));
    }
}
