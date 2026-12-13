<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('bms:backup')->dailyAt('03:30');
Schedule::command('register:leavers')->dailyAt('02:30');
Schedule::command('core:finish-removals')->dailyAt('02:30');
Schedule::command('wh:mint-periods')->dailyAt('00:15');
Schedule::command('queue:work --stop-when-empty --tries=1 --max-time=50')->everyMinute()->withoutOverlapping(5);
