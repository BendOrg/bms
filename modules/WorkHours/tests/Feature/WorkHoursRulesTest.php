<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Obligations\BillTo;
use Modules\WorkHours\Obligations\CarryOverRule;
use Modules\WorkHours\Obligations\OrgBilling;
use Modules\WorkHours\Obligations\OrgPassOn;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\UnknownSettingValue;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\SettingsInForce;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\PolicyFixture;

function whrRulesLine(string $key, string $value, string $from = '2016-07-01'): void
{
    PolicyFixture::set('work-contributions', [$key => $value], $from);
}

function whrAllRulesLines(array $except = []): void
{
    $values = [
        'wh.period_months' => '6', 'wh.period_starts' => '1,7',
        'wh.hours_per_period' => '20', 'wh.hours_per_vacant_lot_period' => '10', 'wh.vacant_lot_owners_owing' => 'one', 'wh.rate_per_hour' => '25',
        'wh.roles_owing' => 'owner, tenant ,member',
        'wh.cutoff_days' => '', 'wh.max_hours_per_day' => '12', 'wh.paper_sheet_log_days' => '7', 'wh.member_tasks_approved' => 'yes', 'wh.carry_over' => 'none',
        'wh.household_offset' => 'yes', 'wh.bill_to' => 'lot_owner', 'wh.org_billing' => 'shortfall',
        'wh.org_rate' => '', 'wh.org_passon' => 'worked', 'wh.org_passon_to' => 'the group',
        'wh.billing_on' => 'no', 'wh.alt_currency_name' => ' Sapphs ',
    ];

    PolicyFixture::accept('work-contributions', array_diff_key($values, array_flip($except)));
}

function whrPeriodStarting(string $date): Period
{
    return Period::containing(CarbonImmutable::parse($date), 6, [1, 7]);
}

it('reads the rate in force on the period start', function () {
    whrAllRulesLines();
    whrRulesLine('wh.rate_per_hour', '30', '2026-10-01');

    $settings = app(PolicySettings::class);

    expect(WorkHoursRules::forPeriod(whrPeriodStarting('2026-07-01'), $settings)->ratePerHour->toFloat())->toBe(25.0)
        ->and(WorkHoursRules::forPeriod(whrPeriodStarting('2027-01-01'), $settings)->ratePerHour->toFloat())->toBe(30.0);
});

it('gives null for the settings that may be empty', function () {
    whrAllRulesLines();

    $rules = WorkHoursRules::forPeriod(whrPeriodStarting('2027-01-01'), app(PolicySettings::class));

    expect($rules->cutoffDays)->toBeNull()
        ->and($rules->orgRate)->toBeNull();
});

it('reads every rule and splits the roles', function () {
    whrAllRulesLines();
    whrRulesLine('wh.cutoff_days', '14');
    whrRulesLine('wh.org_rate', '40.5');

    $r = WorkHoursRules::forPeriod(whrPeriodStarting('2027-01-01'), app(PolicySettings::class));

    expect($r->hoursPerPeriod->toFloat())->toBe(20.0)
        ->and($r->hoursPerVacantLotPeriod->toFloat())->toBe(10.0)
        ->and($r->rolesOwing)->toBe(['owner', 'tenant', 'member'])
        ->and($r->cutoffDays)->toBe(14)
        ->and($r->maxHoursPerDay->toFloat())->toBe(12.0)
        ->and($r->carryOver)->toBe(CarryOverRule::None)
        ->and($r->householdOffset)->toBeTrue()
        ->and($r->billTo)->toBe(BillTo::LotOwner)
        ->and($r->orgBilling)->toBe(OrgBilling::Shortfall)
        ->and($r->orgRate?->toFloat())->toBe(40.5)
        ->and($r->orgPassOn)->toBe(OrgPassOn::Worked)
        ->and($r->orgPassOnTo)->toBe('the group')
        ->and($r->billingOn)->toBeFalse()
        ->and($r->altCurrencyName)->toBe('Sapphs');
});

it('throws MissingPolicySetting when a required setting has no line in force', function () {
    whrAllRulesLines();
    // Remove the line by building rules for a date before any line is in force.
    $early = Period::containing(CarbonImmutable::parse('2010-01-01'), 6, [1, 7]);

    expect(fn () => WorkHoursRules::forPeriod($early, app(PolicySettings::class)))
        ->toThrow(MissingPolicySetting::class);
});

it('finds periods through the calendar and walks back and forward', function () {
    whrAllRulesLines();
    $calendar = app(PeriodCalendar::class);

    $p = $calendar->containing('2026-09-15');

    expect($p->key())->toBe('2026-07-01')
        ->and($calendar->previous($p)->key())->toBe('2026-01-01')
        ->and($calendar->next($p)->key())->toBe('2027-01-01')
        ->and($calendar->fromKey('2027-01-01')->end->toDateString())->toBe('2027-06-30');
});

it('answers 404 for a key that is not a period start', function (string $key) {
    whrAllRulesLines();

    app(PeriodCalendar::class)->fromKey($key);
})->with(['2027-02-01', '2027-01-15', 'nonsense'])->throws(NotFoundHttpException::class);

it('reads no alternative currency name, without stopping, when the setting is missing or blank', function () {
    whrAllRulesLines(['wh.alt_currency_name']);
    expect(WorkHoursRules::forPeriod(whrPeriodStarting('2026-07-01'), app(PolicySettings::class))->altCurrencyName)->toBeNull();

    whrRulesLine('wh.alt_currency_name', '  ');
    expect(WorkHoursRules::forPeriod(whrPeriodStarting('2026-07-01'), app(PolicySettings::class))->altCurrencyName)->toBeNull();
});

it('reads a version that still holds the retired age settings', function () {
    whrAllRulesLines();
    whrRulesLine('wh.adult_age', '18');
    whrRulesLine('wh.exempt_from_age', '');

    $rules = WorkHoursRules::forPeriod(whrPeriodStarting('2026-07-01'), app(PolicySettings::class));

    expect($rules->hoursPerPeriod->toFloat())->toBe(20.0)
        ->and(collect(SettingsInForce::for($rules))->pluck('label')->implode(' '))->not->toContain('Age');
});

it('shows a version holding the retired age settings on its policy page, without them', function () {
    whrAllRulesLines();
    $version = PolicyFixture::set('work-contributions', ['wh.adult_age' => '18', 'wh.exempt_from_age' => '']);
    $admin = Contact::factory()->systemAdmin()->create();

    $this->actingAs($admin)->get("/policies/work-contributions/versions/{$version->number}")
        ->assertOk()
        ->assertDontSee('Age at which hours are owed')
        ->assertDontSee('wh.adult_age');
});

it('stops when the rules are read, naming the setting, on an unknown choice (#205)', function () {
    whrAllRulesLines(['wh.bill_to']);
    whrRulesLine('wh.bill_to', 'the neighbours');

    expect(fn () => WorkHoursRules::forPeriod(whrPeriodStarting('2027-01-01'), app(PolicySettings::class)))
        ->toThrow(UnknownSettingValue::class, "Unknown value 'the neighbours' for the policy setting 'wh.bill_to'.");
});
