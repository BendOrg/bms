<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

it('returns the value from the version in force', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6', 'core.groups_not_leaving' => ''], '2016-07-01');
    PolicyFixture::change('bms-application', ['core.leaving_user_months' => '12'], '2027-01-01');
    $s = app(PolicySettings::class);

    expect($s->get('core.leaving_user_months', '2026-12-31'))->toBe('6')
        ->and($s->get('core.leaving_user_months', '2027-01-01'))->toBe('12')
        ->and($s->versionInForce('bms-application', '2027-01-01')->number)->toBe(2)
        ->and($s->versionInForce('bms-application', '2016-06-30'))->toBeNull();
});

it('throws before the first version and when the version lacks the key', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6'], '2020-01-01');
    $s = app(PolicySettings::class);

    expect(fn () => $s->get('core.leaving_user_months', '2019-12-31'))
        ->toThrow(MissingPolicySetting::class, "No policy setting 'core.leaving_user_months' in force on 2019-12-31. Add it in a version of its policy under Policies.")
        ->and(fn () => $s->get('core.groups_not_leaving', '2020-06-01'))->toThrow(MissingPolicySetting::class);
});

it('ignores a withdrawn or rejected version', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6'], '2020-01-01');
    foreach ([PolicyVersion::WITHDRAWN, PolicyVersion::REJECTED] as $i => $status) {
        $v = PolicyFixture::change('bms-application', ['core.leaving_user_months' => '99'], '2021-0'.($i + 1).'-01');
        $v->status = $status;
        $v->save();
    }

    expect(app(PolicySettings::class)->get('core.leaving_user_months', '2022-01-01'))->toBe('6');
});
