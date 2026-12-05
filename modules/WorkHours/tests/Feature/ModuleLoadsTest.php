<?php

use Modules\Core\Settings\SettingRegistry;

it('registers every work-hours setting', function (string $key) {
    expect(app(SettingRegistry::class)->has($key))->toBeTrue();
})->with([
    'wh.period_months', 'wh.period_starts', 'wh.hours_per_period', 'wh.hours_per_vacant_lot_period',
    'wh.rate_per_hour', 'wh.adult_age', 'wh.exempt_from_age', 'wh.cutoff_days', 'wh.max_hours_per_day',
    'wh.carry_over', 'wh.household_offset', 'wh.bill_to', 'wh.org_billing', 'wh.org_rate',
    'wh.org_passon', 'wh.org_passon_to', 'wh.billing_on', 'wh.board_nudge', 'wh.board_flag_over_percent',
]);

it('registers the workhours view namespace and migrations path', function () {
    expect(app('view')->getFinder()->getHints())->toHaveKey('workhours')
        ->and(app('migrator')->paths())->toContain(base_path('modules/WorkHours/database/migrations'));
});
