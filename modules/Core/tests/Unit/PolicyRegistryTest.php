<?php

use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Tests\TestCase;

uses(TestCase::class);

it('refuses a setting without a policy', fn () => new SettingDefinition('x.y', 'core', 'X', 'text'))
    ->throws(InvalidArgumentException::class);

it('refuses a setting whose policy is not declared', function () {
    app(SettingRegistry::class)->define(new SettingDefinition('x.y', 'core', 'X', 'text', policy: 'nope'));
})->throws(InvalidArgumentException::class, 'not declared');

it('declares the two settings policies with all their settings', function () {
    $r = app(PolicyRegistry::class);
    expect(array_keys($r->all()))->toContain('work-contributions', 'bms-application');
    expect(collect(app(SettingRegistry::class)->forPolicy('work-contributions'))->pluck('key'))->toContain('wh.period_months', 'wh.alt_currency_name', 'wh.paper_sheet_log_days')->toHaveCount(20);
    expect(collect(app(SettingRegistry::class)->forPolicy('bms-application'))->pluck('key')->all())->toBe(['core.roll_keep_years', 'core.leaving_user_months', 'core.groups_not_leaving', 'core.leaving_grace_days', 'register.stay_max_months', 'register.declared_stays_count']);
});
