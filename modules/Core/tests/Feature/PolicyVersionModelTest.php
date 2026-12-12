<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Policy;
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

it('ignores drafts, rejected and withdrawn versions when finding the one in force', function () {
    $policy = app(PolicyRegistry::class)->row('bms-application');
    $accepted = PolicyFixture::accept('bms-application', ['core.former_resident_months' => '6'], '2016-07-01');
    foreach ([PolicyVersion::DRAFT, PolicyVersion::REJECTED, PolicyVersion::WITHDRAWN] as $status) {
        $v = PolicyFixture::accept('bms-application', ['core.former_resident_months' => '99'], '2020-01-0'.(1 + $policy->versions()->count() % 8));
        $v->status = $status;
        $v->save();
    }

    expect(PolicyVersion::inForce($policy, '2030-01-01')->id)->toBe($accepted->id);
});

it('refuses changing in_effect_from on a saved version', function () {
    $v = PolicyFixture::accept('bms-application', ['core.former_resident_months' => '6']);
    $v->in_effect_from = '2030-01-01';
    expect(fn () => $v->save())->toThrow(LogicException::class);
});

it('never deletes a policy, a version or a version setting', function () {
    $v = PolicyFixture::accept('bms-application', ['core.former_resident_months' => '6']);
    expect(fn () => $v->settings()->first()->delete())->toThrow(LogicException::class)
        ->and(fn () => $v->delete())->toThrow(LogicException::class)
        ->and(fn () => $v->policy->delete())->toThrow(LogicException::class)
        ->and(fn () => $v->policy->forceDelete())->toThrow(LogicException::class);
});

it('returns the same policy row when asked twice', function () {
    $a = app(PolicyRegistry::class)->row('work-contributions');
    $b = app(PolicyRegistry::class)->row('work-contributions');
    expect($a->id)->toBe($b->id)
        ->and(Policy::query()->where('key', 'work-contributions')->count())->toBe(1);
});
