<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Modules\Core\Console\ReportNightlyFailure;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nightly jobs. Times are Australia/Sydney (config/app.php). Keep them out of
// 02:00 to 03:59: when daylight saving ends that hour happens twice and when it
// starts it is skipped, so a job there can run twice or not at its time. Every
// nightly job must still be safe to run twice. The lock lasts two hours, so a
// run that dies never blocks the next night. A failure mails bms.ops_email.
$nightly = [
    'wh:mint-periods' => '00:15',
    'queue:prune-failed --hours='.config('bms.failed_jobs_keep_hours') => '00:45',
    'register:leavers' => '01:10',
    'core:finish-removals' => '01:30',
    'bms:backup' => '04:30',
];
foreach ($nightly as $command => $time) {
    Schedule::command($command)->dailyAt($time)->withoutOverlapping(120)->onFailure(ReportNightlyFailure::for($command));
}

Schedule::command('queue:work --stop-when-empty --tries=1 --max-time=50')->everyMinute()->withoutOverlapping(5);
