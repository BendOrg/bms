<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\VersionValues;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

it('refuses changing a saved version value, date or note', function () {
    $v = PolicyFixture::accept('bms-application', ['core.former_resident_months' => '6', 'core.levels_not_leaving' => '']);
    expect(fn () => tap($v, fn ($v) => $v->note = 'x')->save())->toThrow(LogicException::class);
    expect(fn () => tap($v->settings()->first(), fn ($s) => $s->value = '9')->save())->toThrow(LogicException::class);
});

it('finds the version in force on a date', function () {
    PolicyFixture::accept('bms-application', ['core.former_resident_months' => '6', 'core.levels_not_leaving' => ''], '2016-07-01');
    PolicyFixture::change('bms-application', ['core.former_resident_months' => '12'], '2027-01-01');
    $p = app(PolicyRegistry::class)->row('bms-application');
    expect(PolicyVersion::inForce($p, '2026-12-31')->values()['core.former_resident_months'])->toBe('6')
        ->and(PolicyVersion::inForce($p, '2027-01-01')->values()['core.former_resident_months'])->toBe('12')
        ->and(PolicyVersion::inForce($p, '2016-06-30'))->toBeNull();
});

it('writes audit entries for a new version', function () {
    PolicyFixture::accept('bms-application', ['core.former_resident_months' => '6', 'core.levels_not_leaving' => '']);
    expect(AuditEntry::query()->where('module', 'core')->count())->toBeGreaterThan(0);
});

it('reads values from a version and names the policy when one is missing', function () {
    $v = PolicyFixture::accept('bms-application', ['core.former_resident_months' => '6']);
    $values = new VersionValues($v->load('policy'));
    expect($values->number('core.former_resident_months'))->toBe(6.0);
    expect(fn () => $values->get('core.levels_not_leaving'))
        ->toThrow(MissingPolicySetting::class, "The BMS Application Policy, version 1, has no value for 'core.levels_not_leaving'.");
});
