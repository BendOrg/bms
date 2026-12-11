<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodSettingsMismatch;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(RefreshDatabase::class);

function rulesLine(string $key, string $value, string $from = '2016-11-19'): void
{
    $line = new PolicySetting(['setting_key' => $key, 'value' => $value, 'effective_from' => $from, 'decision_ref' => 'Test']);
    $line->save();
}

function allRulesLines(): void
{
    foreach ([
        'wh.period_months' => '6', 'wh.period_starts' => '1,7',
        'wh.hours_per_period' => '20', 'wh.hours_per_vacant_lot_period' => '10', 'wh.vacant_lot_owners_owing' => 'one', 'wh.rate_per_hour' => '25',
        'wh.adult_age' => '18', 'wh.exempt_from_age' => '', 'wh.roles_owing' => 'owner, tenant ,member',
        'wh.cutoff_days' => '', 'wh.max_hours_per_day' => '12', 'wh.carry_over' => 'none',
        'wh.household_offset' => 'yes', 'wh.bill_to' => 'lot_owner', 'wh.org_billing' => 'shortfall',
        'wh.org_rate' => '', 'wh.org_passon' => 'worked', 'wh.org_passon_to' => 'the group',
        'wh.billing_on' => 'no', 'wh.alt_currency_name' => ' Sapphs ',
    ] as $key => $value) {
        rulesLine($key, $value);
    }
}

function periodStarting(string $date): Period
{
    return Period::containing(CarbonImmutable::parse($date), 6, [1, 7]);
}

it('reads the rate in force on the period start', function () {
    allRulesLines();
    rulesLine('wh.rate_per_hour', '30', '2026-10-01');

    $settings = app(PolicySettings::class);

    expect(WorkHoursRules::forPeriod(periodStarting('2026-07-01'), $settings)->ratePerHour)->toBe(25.0)
        ->and(WorkHoursRules::forPeriod(periodStarting('2027-01-01'), $settings)->ratePerHour)->toBe(30.0);
});

it('gives null for the settings that may be empty', function () {
    allRulesLines();

    $rules = WorkHoursRules::forPeriod(periodStarting('2027-01-01'), app(PolicySettings::class));

    expect($rules->exemptFromAge)->toBeNull()
        ->and($rules->cutoffDays)->toBeNull()
        ->and($rules->orgRate)->toBeNull();
});

it('reads every rule and splits the roles', function () {
    allRulesLines();
    rulesLine('wh.cutoff_days', '14');
    rulesLine('wh.exempt_from_age', '70');
    rulesLine('wh.org_rate', '40.5');

    $r = WorkHoursRules::forPeriod(periodStarting('2027-01-01'), app(PolicySettings::class));

    expect($r->hoursPerPeriod)->toBe(20.0)
        ->and($r->hoursPerVacantLotPeriod)->toBe(10.0)
        ->and($r->adultAge)->toBe(18)
        ->and($r->exemptFromAge)->toBe(70)
        ->and($r->rolesOwing)->toBe(['owner', 'tenant', 'member'])
        ->and($r->cutoffDays)->toBe(14)
        ->and($r->maxHoursPerDay)->toBe(12.0)
        ->and($r->carryOver)->toBe('none')
        ->and($r->householdOffset)->toBeTrue()
        ->and($r->billTo)->toBe('lot_owner')
        ->and($r->orgBilling)->toBe('shortfall')
        ->and($r->orgRate)->toBe(40.5)
        ->and($r->orgPassOn)->toBe('worked')
        ->and($r->orgPassOnTo)->toBe('the group')
        ->and($r->billingOn)->toBeFalse()
        ->and($r->altCurrencyName)->toBe('Sapphs');
});

it('throws MissingPolicySetting when a required setting has no line in force', function () {
    allRulesLines();
    // Remove the line by building rules for a date before any line is in force.
    $early = Period::containing(CarbonImmutable::parse('2010-01-01'), 6, [1, 7]);

    expect(fn () => WorkHoursRules::forPeriod($early, app(PolicySettings::class)))
        ->toThrow(MissingPolicySetting::class);
});

it('finds periods through the calendar and walks back and forward', function () {
    allRulesLines();
    $calendar = app(PeriodCalendar::class);

    $p = $calendar->containing('2026-09-15');

    expect($p->key())->toBe('2026-07-01')
        ->and($calendar->previous($p)->key())->toBe('2026-01-01')
        ->and($calendar->next($p)->key())->toBe('2027-01-01')
        ->and($calendar->fromKey('2027-01-01')->end->toDateString())->toBe('2027-06-30');
});

it('answers 404 for a key that is not a period start', function (string $key) {
    allRulesLines();

    app(PeriodCalendar::class)->fromKey($key);
})->with(['2027-02-01', '2027-01-15', 'nonsense'])->throws(NotFoundHttpException::class);

it('refuses starts and length that do not fit together', function () {
    rulesLine('wh.period_months', '6');
    rulesLine('wh.period_starts', '1,4,7,10');

    expect(fn () => app(PeriodCalendar::class)->containing('2027-02-01'))
        ->toThrow(PeriodSettingsMismatch::class, 'wh.period_months');
});

it('shows a plain 503 naming both settings when they do not fit', function () {
    rulesLine('wh.period_months', '6');
    rulesLine('wh.period_starts', '1,4,7,10');
    Route::middleware('web')->get('/test-period-mismatch', fn () => app(PeriodCalendar::class)->containing('2027-02-01')->key());

    $this->get('/test-period-mismatch')
        ->assertStatus(503)
        ->assertSee('wh.period_months')
        ->assertSee('wh.period_starts')
        ->assertSee('2027-02-01')
        ->assertSee('Policy settings')
        ->assertSee('The period settings do not fit together')
        ->assertDontSee('A policy setting is missing')
        ->assertDontSee('Stack trace');
});

it('reads no alternative currency name, without stopping, when the setting is missing or blank', function () {
    allRulesLines();
    PolicySetting::where('setting_key', 'wh.alt_currency_name')->delete();
    expect(WorkHoursRules::forPeriod(periodStarting('2026-07-01'), app(PolicySettings::class))->altCurrencyName)->toBeNull();

    rulesLine('wh.alt_currency_name', '  ');
    expect(WorkHoursRules::forPeriod(periodStarting('2026-07-01'), app(PolicySettings::class))->altCurrencyName)->toBeNull();
});
