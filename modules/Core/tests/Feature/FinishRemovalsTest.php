<?php

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Policies\AddSettingToVersions;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingRegistry;
use Tests\Support\PolicyFixture;
use Tests\Support\RemovalFixture;

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney')));

it('runs every night at half past one', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains($event->command, 'core:finish-removals'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('30 1 * * *');
});

it('seeds the keeping period as 7', function () {
    PolicySeeding::seed('bms-application');

    expect(PolicySeeding::values('bms-application')['core.roll_keep_years'])->toBe('7')
        ->and(app(PolicySettings::class)->get('core.roll_keep_years', '2027-01-20'))->toBe('7');
});

it('adds a blank keeping period to existing versions', function () {
    $first = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => ''], '2016-07-01');
    $second = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6', 'core.groups_not_leaving' => ''], '2020-01-01');

    expect(app(AddSettingToVersions::class)('core.roll_keep_years', ''))->toBe(2)
        ->and($first->values())->toBe(['core.groups_not_leaving' => '', 'core.leaving_user_months' => '3', 'core.roll_keep_years' => ''])
        ->and($second->values()['core.roll_keep_years'])->toBe('')
        ->and(app(AddSettingToVersions::class)('core.roll_keep_years', ''))->toBe(0);
});

it('logs a failed query without its values', function () {
    $log = RemovalFixture::logFile();

    try {
        DB::select('select * from made_up_missing_table where first_name = ?', ['Fenella Secretname']);
    } catch (QueryException $e) {
        report($e);
    }

    $written = (string) file_get_contents($log);
    expect($written)->toContain('A database query failed')
        ->and($written)->toContain('made_up_missing_table where first_name = ?')
        ->and($written)->not->toContain('Secretname');
});

it('takes only a blank or a whole number of years from 1 to 100 as the keeping period', function () {
    $check = app(SettingRegistry::class)->find('core.roll_keep_years')->check;

    foreach (['', '1', '7', '100'] as $fine) {
        expect($check($fine, '2027-01-01'))->toBeNull();
    }
    foreach (['0', '101', '7.5', '-3', 'seven', '1e2', '007000', ' 7x'] as $wrong) {
        expect($check($wrong, '2027-01-01'))->toBe('Give a whole number of years from 1 to 100, or leave it empty.');
    }
});
