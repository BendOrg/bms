<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Policies\AddSettingToVersions;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\VersionValues;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

it('refuses changing a saved version value, date or note', function () {
    $v = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6', 'core.groups_not_leaving' => '']);
    expect(fn () => tap($v, fn ($v) => $v->note = 'x')->save())->toThrow(LogicException::class);
    expect(fn () => tap($v->settings()->first(), fn ($s) => $s->value = '9')->save())->toThrow(LogicException::class);
});

it('finds the version in force on a date', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6', 'core.groups_not_leaving' => ''], '2016-07-01');
    PolicyFixture::change('bms-application', ['core.leaving_user_months' => '12'], '2027-01-01');
    $p = app(PolicyRegistry::class)->row('bms-application');
    expect(PolicyVersion::inForce($p, '2026-12-31')->values()['core.leaving_user_months'])->toBe('6')
        ->and(PolicyVersion::inForce($p, '2027-01-01')->values()['core.leaving_user_months'])->toBe('12')
        ->and(PolicyVersion::inForce($p, '2016-06-30'))->toBeNull();
});

it('writes audit entries for a new version', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6', 'core.groups_not_leaving' => '']);
    expect(AuditEntry::query()->where('module', 'core')->count())->toBeGreaterThan(0);
});

it('reads values from a version and names the policy when one is missing', function () {
    $v = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);
    $values = new VersionValues($v->load('policy'));
    expect($values->number('core.leaving_user_months'))->toBe(6.0);
    expect(fn () => $values->get('core.groups_not_leaving'))
        ->toThrow(MissingPolicySetting::class, "The BMS Application Policy, version 1, has no value for 'core.groups_not_leaving'.");
});

it('ignores drafts, rejected and withdrawn versions when finding the one in force', function () {
    $policy = app(PolicyRegistry::class)->row('bms-application');
    $accepted = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6'], '2016-07-01');
    foreach ([PolicyVersion::DRAFT, PolicyVersion::REJECTED, PolicyVersion::WITHDRAWN] as $status) {
        $v = PolicyFixture::draft('bms-application', ['core.leaving_user_months' => '99'], '2020-01-0'.(1 + $policy->versions()->count() % 8));
        if ($status !== PolicyVersion::DRAFT) {
            $v->status = $status;
            $v->status_reason = 'Test';
            $v->save();
        }
    }

    expect(PolicyVersion::inForce($policy, '2030-01-01')->id)->toBe($accepted->id);
});

it('refuses changing in_effect_from on a saved version', function () {
    $v = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);
    $v->in_effect_from = '2030-01-01';
    expect(fn () => $v->save())->toThrow(LogicException::class);
});

it('never deletes a policy, a version or a version setting', function () {
    $v = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);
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

it('refuses a new setting line on a version that is not a draft (#171)', function () {
    $v = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);

    $line = new PolicyVersionSetting;
    $line->policy_version_id = $v->id;
    $line->setting_key = 'core.roll_keep_years';
    $line->value = '7';

    expect(fn () => $line->save())->toThrow(LogicException::class, 'only into a draft')
        ->and($v->values())->toBe(['core.leaving_user_months' => '6']);
});

it('adds a setting line to a draft', function () {
    $draft = PolicyFixture::draft('bms-application', [], '2030-01-01');

    $line = new PolicyVersionSetting;
    $line->policy_version_id = $draft->id;
    $line->setting_key = 'core.roll_keep_years';
    $line->value = '7';
    $line->save();

    expect($draft->values())->toBe(['core.roll_keep_years' => '7']);
});

it('adds a new setting to existing versions only as a blank (#171)', function () {
    $v = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);

    expect(fn () => app(AddSettingToVersions::class)('core.roll_keep_years', '7'))->toThrow(LogicException::class, 'blank')
        ->and(fn () => app(AddSettingToVersions::class)('core.roll_keep_years', ' 0 '))->toThrow(LogicException::class, 'blank')
        ->and($v->values())->toBe(['core.leaving_user_months' => '6'])
        ->and(app(AddSettingToVersions::class)('core.roll_keep_years'))->toBe(1)
        ->and($v->values()['core.roll_keep_years'])->toBe('');
});

it('passes over a setting that is no longer defined (#171)', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);

    expect(app(AddSettingToVersions::class)('core.no_such_setting', ''))->toBe(0)
        ->and(PolicyVersionSetting::query()->where('setting_key', 'core.no_such_setting')->exists())->toBeFalse();
});

it('moves a version only along its lifecycle (#177)', function () {
    $v = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);

    foreach ([PolicyVersion::DRAFT, PolicyVersion::REJECTED] as $status) {
        $fresh = PolicyVersion::query()->findOrFail($v->id);
        $fresh->status = $status;
        expect(fn () => $fresh->save())->toThrow(LogicException::class, 'accepted');
    }

    $v->status = PolicyVersion::WITHDRAWN;
    $v->status_reason = 'Test';
    $v->save();
    $v->status = PolicyVersion::ACCEPTED;
    expect(fn () => $v->save())->toThrow(LogicException::class, 'withdrawn')
        ->and(PolicyVersion::query()->findOrFail($v->id)->status)->toBe(PolicyVersion::WITHDRAWN);
});

it('refuses a change of reviewer without a change of status (#177)', function () {
    $v = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);
    $v->reviewed_by = 12345;

    expect(fn () => $v->save())->toThrow(LogicException::class);
});
