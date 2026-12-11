<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;

uses(RefreshDatabase::class);

function periodInForce(string $key, string $value, string $from = '2026-01-01'): void
{
    $line = new PolicySetting(['setting_key' => $key, 'value' => $value, 'effective_from' => $from, 'decision_ref' => 'Test']);
    $line->save();
}

function postPeriodLine(string $key, string $value, string $from): TestResponse
{
    test()->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());

    return test()->post('/settings', ['setting_key' => $key, 'value' => $value, 'effective_from' => $from, 'decision_ref' => 'AGM 2026']);
}

it('refuses period starts that are not evenly spaced', function () {
    periodInForce('wh.period_months', '6');

    postPeriodLine('wh.period_starts', '1,5', '2027-01-01')->assertSessionHasErrors('value');
    expect(PolicySetting::query()->where('setting_key', 'wh.period_starts')->count())->toBe(0);
});

it('refuses a period length that does not divide the year', function (string $months) {
    postPeriodLine('wh.period_months', $months, '2027-01-01')->assertSessionHasErrors('value');
})->with(['5', '0', 'abc']);

it('refuses period starts with a duplicate', function () {
    postPeriodLine('wh.period_starts', '1,1,7,7', '2027-01-01')->assertSessionHasErrors('value');
});

it('refuses a starts line that does not begin on the first of one of its own months', function (string $from) {
    postPeriodLine('wh.period_starts', '1,7', $from)->assertSessionHasErrors('value');
})->with(['2027-02-01', '2027-01-15']);

it('lets the spacing change from half-yearly to quarterly', function () {
    periodInForce('wh.period_starts', '1,7');
    periodInForce('wh.period_months', '6');

    postPeriodLine('wh.period_starts', '1,4,7,10', '2027-01-01')->assertSessionHasNoErrors();
    postPeriodLine('wh.period_months', '3', '2027-01-01')->assertSessionHasNoErrors();
});

it('refuses a period setting that does not start on a period start', function () {
    periodInForce('wh.period_starts', '1,7');
    periodInForce('wh.period_months', '6');

    postPeriodLine('wh.period_months', '6', '2027-03-01')->assertSessionHasErrors('value');
    expect(session('errors')->first('value'))->toContain('first day of a period');
});

it('accepts 1,7 with 6 months from 2027-01-01', function () {
    postPeriodLine('wh.period_starts', '1,7', '2027-01-01')->assertSessionHasNoErrors();
    postPeriodLine('wh.period_months', '6', '2027-01-01')->assertSessionHasNoErrors();

    expect(PolicySetting::query()->count())->toBe(2);
});
