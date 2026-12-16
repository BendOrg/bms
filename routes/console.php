<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nightly jobs. Times are Australia/Sydney (config/app.php). Keep them out of
// 02:00 to 03:59: when daylight saving ends that hour happens twice and when it
// starts it is skipped, so a job there can run twice or not at its time. Every
// nightly job must still be safe to run twice. The lock lasts two hours, so a
// run that dies never blocks the next night.
Schedule::command('wh:mint-periods')->dailyAt('00:15')->withoutOverlapping(120);
Schedule::command('register:leavers')->dailyAt('01:10')->withoutOverlapping(120);
Schedule::command('core:finish-removals')->dailyAt('01:30')->withoutOverlapping(120);
Schedule::command('bms:backup')->dailyAt('04:30')->withoutOverlapping(120);
Schedule::command('queue:work --stop-when-empty --tries=1 --max-time=50')->everyMinute()->withoutOverlapping(5);
