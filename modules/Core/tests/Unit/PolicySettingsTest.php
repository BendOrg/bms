<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Modules\Core\Settings\VersionValues;
use Tests\Support\PolicyFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function addLine(string $key, string $value, string $from): PolicyVersion
{
    return PolicyFixture::set('work-contributions', [$key => $value], $from);
}

function oldPolicyLine(string $key, string $value, string $from, string $ref = 'Test decision'): PolicySetting
{
    $line = new PolicySetting;
    $line->setting_key = $key;
    $line->value = $value;
    $line->effective_from = $from;
    $line->decision_ref = $ref;
    $line->save();

    return $line;
}

beforeEach(function () {
    app(SettingRegistry::class)->define(
        new SettingDefinition('wh.rate_dollars', 'wh', 'Rate in dollars', 'money', policy: 'work-contributions'),
        new SettingDefinition('wh.start_months', 'wh', 'Start months', 'months', policy: 'work-contributions'),
        new SettingDefinition('wh.sharing', 'wh', 'Share hours', 'yesno', policy: 'work-contributions'),
        new SettingDefinition('wh.age_max', 'wh', 'Upper age', 'number', policy: 'work-contributions'),
    );
    $this->settings = app(PolicySettings::class);
});

it('returns the value in force on a date', function () {
    addLine('wh.rate_dollars', '20', '2016-11-19');
    addLine('wh.rate_dollars', '25', '2022-07-01');

    expect($this->settings->get('wh.rate_dollars', '2022-06-30'))->toBe('20')
        ->and($this->settings->get('wh.rate_dollars', '2022-07-01'))->toBe('25')
        ->and($this->settings->get('wh.rate_dollars', Carbon\Carbon::parse('2030-01-01')))->toBe('25')
        ->and(setting('wh.rate_dollars', '2017-01-01'))->toBe('20');
});

it('honours a version added later with an earlier date', function () {
    addLine('wh.rate_dollars', '20', '2016-11-19');
    addLine('wh.rate_dollars', '25', '2022-07-01');
    addLine('wh.rate_dollars', '22', '2020-01-01');

    expect($this->settings->get('wh.rate_dollars', '2021-01-01'))->toBe('22')
        ->and($this->settings->get('wh.rate_dollars', '2022-07-01'))->toBe('25');
});

it('ignores a withdrawn version', function () {
    addLine('wh.rate_dollars', '20', '2016-11-19');
    $wrong = addLine('wh.rate_dollars', '99', '2022-07-01');
    $wrong->status = PolicyVersion::WITHDRAWN;
    $wrong->save();

    expect($this->settings->get('wh.rate_dollars', '2023-01-01'))->toBe('20');
});

it('uses today when no date is given', function () {
    addLine('wh.rate_dollars', '20', '2016-11-19');
    addLine('wh.rate_dollars', '30', now()->addDays(10)->toDateString());

    expect($this->settings->get('wh.rate_dollars'))->toBe('20');
});

it('throws with the key and date when nothing is in force', function () {
    addLine('wh.rate_dollars', '20', '2016-11-19');

    expect(fn () => $this->settings->get('wh.rate_dollars', '2016-11-18'))
        ->toThrow(MissingPolicySetting::class, "No policy setting 'wh.rate_dollars' in force on 2016-11-18. Add it in a version of its policy under Policies.");
    expect(fn () => $this->settings->get('wh.sharing', '2027-01-01'))
        ->toThrow(MissingPolicySetting::class, "No policy setting 'wh.sharing' in force on 2027-01-01.");
});

it('refuses a key that is not defined, even when versions hold it', function () {
    addLine('wh.mystery', '1', '2016-11-19');

    expect(fn () => $this->settings->get('wh.mystery', '2027-01-01'))->toThrow(InvalidArgumentException::class);
});

it('parses months, numbers and yes/no', function () {
    addLine('wh.start_months', '1,7', '2016-11-19');
    addLine('wh.rate_dollars', '25.5', '2016-11-19');
    addLine('wh.sharing', 'no', '2016-11-19');
    addLine('wh.age_max', '', '2016-11-19');

    expect($this->settings->months('wh.start_months', '2020-01-01'))->toBe([1, 7])
        ->and($this->settings->number('wh.rate_dollars', '2020-01-01'))->toBe(25.5)
        ->and($this->settings->yes('wh.sharing', '2020-01-01'))->toBeFalse()
        ->and($this->settings->get('wh.age_max', '2020-01-01'))->toBe('');
});

it('does not turn an empty number into zero', function () {
    addLine('wh.age_max', '', '2016-11-19');

    expect(fn () => $this->settings->number('wh.age_max', '2020-01-01'))->toThrow(UnexpectedValueException::class);
});

it('never deletes a line', function () {
    $line = oldPolicyLine('wh.rate_dollars', '20', '2016-11-19');

    expect(fn () => $line->delete())->toThrow(LogicException::class);
});

it('refuses to edit a line, but allows withdrawing it', function () {
    $line = oldPolicyLine('wh.rate_dollars', '20', '2016-11-19');

    $line->value = '21';
    expect(fn () => $line->save())->toThrow(LogicException::class, 'Policy setting lines are never edited; withdraw and add a new line');
    expect(fn () => $line->refresh()->update(['decision_ref' => 'other']))->toThrow(LogicException::class);
    expect($line->refresh()->value)->toBe('20');

    $line->withdraw('Wrong');
    expect($line->refresh()->withdrawn_at)->not->toBeNull();
});

it('reads the date of a UTC instant in the app timezone', function () {
    config(['app.timezone' => 'Australia/Sydney']);
    addLine('wh.rate_dollars', '10.00', '2027-01-01');
    addLine('wh.rate_dollars', '12.00', '2027-01-02');

    // 31 Dec 2026 14:00 UTC is 1 Jan 2027 01:00 in Sydney; 1 Jan 23:30 UTC is already 2 Jan.
    expect($this->settings->get('wh.rate_dollars', CarbonImmutable::parse('2026-12-31 14:00', 'UTC')))->toBe('10.00')
        ->and($this->settings->get('wh.rate_dollars', CarbonImmutable::parse('2027-01-01 23:30', 'UTC')))->toBe('12.00')
        ->and($this->settings->get('wh.rate_dollars', '2027-01-01'))->toBe('10.00');
});

it('reads money as whole cents, never through a float (#172)', function () {
    addLine('wh.rate_dollars', '25', '2016-11-19');
    addLine('wh.rate_dollars', '25.5', '2020-01-01');
    addLine('wh.rate_dollars', '0.07', '2021-01-01');
    addLine('wh.rate_dollars', '1234567.89', '2022-01-01');
    addLine('wh.rate_dollars', '', '2023-01-01');

    expect($this->settings->money('wh.rate_dollars', '2017-01-01'))->toBe(2500)
        ->and($this->settings->money('wh.rate_dollars', '2020-01-01'))->toBe(2550)
        ->and($this->settings->money('wh.rate_dollars', '2021-01-01'))->toBe(7)
        ->and($this->settings->money('wh.rate_dollars', '2022-01-01'))->toBe(123456789)
        ->and(fn () => $this->settings->money('wh.rate_dollars', '2023-01-01'))->toThrow(UnexpectedValueException::class)
        ->and((new VersionValues(PolicyVersion::query()->where('number', 2)->firstOrFail()))->money('wh.rate_dollars'))->toBe(2550);
});

it('refuses a money value that is not dollars and cents (#172)', function () {
    addLine('wh.rate_dollars', '1e3', '2016-11-19');

    expect(fn () => $this->settings->money('wh.rate_dollars', '2017-01-01'))->toThrow(UnexpectedValueException::class);
});

it('reads a policy version once per date and request (#172)', function () {
    addLine('wh.rate_dollars', '20', '2016-11-19');
    addLine('wh.age_max', '70', '2016-11-19');
    $this->settings = app(PolicySettings::class);
    $this->settings->get('wh.rate_dollars', '2020-01-01');

    DB::enableQueryLog();
    DB::flushQueryLog();
    foreach (range(1, 20) as $i) {
        $this->settings->get('wh.rate_dollars', '2020-01-01');
        $this->settings->number('wh.age_max', '2020-01-01');
        app(PolicySettings::class)->get('wh.rate_dollars', '2020-01-01');
    }

    expect(DB::getQueryLog())->toBe([]);
});

it('reads a value changed during the request (#172)', function () {
    addLine('wh.rate_dollars', '20', '2016-11-19');
    expect($this->settings->get('wh.rate_dollars', '2030-01-01'))->toBe('20');

    addLine('wh.rate_dollars', '30', '2020-01-01');

    expect($this->settings->get('wh.rate_dollars', '2030-01-01'))->toBe('30');
});

it('finds no version in force without making the policy row (#172)', function () {
    $entries = AuditEntry::query()->count();

    expect($this->settings->versionInForce('work-contributions', '2020-01-01'))->toBeNull()
        ->and(Policy::query()->where('key', 'work-contributions')->exists())->toBeFalse()
        ->and(AuditEntry::query()->count())->toBe($entries);
});
