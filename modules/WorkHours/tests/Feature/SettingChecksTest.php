<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

function periodInForce(string $key, string $value, string $from = '2026-01-01'): void
{
    PolicyFixture::set('work-contributions', [$key => $value], $from);
}

function postPeriodLine(string $key, string $value, string $from): TestResponse
{
    test()->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());

    return test()->post('/settings', ['setting_key' => $key, 'value' => $value, 'effective_from' => $from, 'decision_ref' => 'AGM 2026']);
}

it('refuses period starts with a duplicate', function () {
    postPeriodLine('wh.period_starts', '1,1,7,7', '2027-01-01')->assertSessionHasErrors('value');
});

it('lets the spacing change from half-yearly to quarterly', function () {
    periodInForce('wh.period_starts', '1,7');
    periodInForce('wh.period_months', '6');

    postPeriodLine('wh.period_starts', '1,4,7,10', '2027-01-01')->assertSessionHasNoErrors();
    postPeriodLine('wh.period_months', '3', '2027-01-01')->assertSessionHasNoErrors();
});

it('accepts 1,7 with 6 months from 2027-01-01', function () {
    postPeriodLine('wh.period_starts', '1,7', '2027-01-01')->assertSessionHasNoErrors();
    postPeriodLine('wh.period_months', '6', '2027-01-01')->assertSessionHasNoErrors();

    expect(PolicySetting::query()->count())->toBe(2);
});
