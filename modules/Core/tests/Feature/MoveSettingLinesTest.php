<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Policies\MoveSettingLines;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;

uses(RefreshDatabase::class);

function oldLine(string $key, string $value, string $from, string $ref = 'Decision', ?int $by = null): PolicySetting
{
    $line = new PolicySetting;
    $line->setting_key = $key;
    $line->value = $value;
    $line->effective_from = $from;
    $line->decision_ref = $ref;
    $line->created_by = $by;
    $line->save();

    return $line;
}

it('turns dated lines into versions that give the same value on every date', function () {
    oldLine('core.former_resident_months', '6', '2020-01-01', 'CC 1');
    oldLine('core.levels_not_leaving', '', '2021-05-01', 'CC 2');
    oldLine('core.former_resident_months', '12', '2023-03-01', 'CC 3');
    $gone = oldLine('core.former_resident_months', '99', '2022-01-01', 'Mistake');
    $gone->withdraw('Typing mistake');

    app(MoveSettingLines::class)();
    $s = app(PolicySettings::class);

    expect($s->get('core.former_resident_months', '2020-06-01'))->toBe('6')
        ->and($s->get('core.former_resident_months', '2023-03-01'))->toBe('12')
        ->and(fn () => $s->get('core.levels_not_leaving', '2020-06-01'))->toThrow(MissingPolicySetting::class)
        ->and($s->get('core.levels_not_leaving', '2021-05-01'))->toBe('')
        ->and(fn () => $s->get('core.former_resident_months', '2019-12-31'))->toThrow(MissingPolicySetting::class);

    $versions = app(PolicyRegistry::class)->row('bms-application')->versions()->orderBy('number')->get();
    expect($versions->pluck('in_effect_from')->map->toDateString()->all())->toBe(['2020-01-01', '2021-05-01', '2023-03-01'])
        ->and($versions->pluck('number')->all())->toBe([1, 2, 3])
        ->and($versions->first()->adopted_by)->toBe('Taken over from the old settings')
        ->and($versions->first()->status)->toBe(PolicyVersion::ACCEPTED)
        ->and($versions->first()->note)->toBe('CC 1')
        ->and($versions->first()->reviewed_by)->toBeNull();
});

it('is a no-op on an empty table', function () {
    app(MoveSettingLines::class)();

    expect(PolicyVersion::query()->count())->toBe(0);
});

it('stops, naming the keys, when a line has a setting no policy defines', function () {
    oldLine('core.former_resident_months', '6', '2020-01-01');
    oldLine('zz.mystery', '1', '2020-01-01');

    expect(fn () => app(MoveSettingLines::class)())->toThrow(RuntimeException::class, 'zz.mystery')
        ->and(PolicyVersion::query()->count())->toBe(0);
});

it('keeps old PolicySetting lines out of seeders and tests', function () {
    // Allowed: this file (feeds the move), PolicySettingsTest (tests the old model), ModuleOffTest (old page, until Task 4),
    // PolicySettingsPageTest and SupersedeSettingTest (tests of the old page, removed with it in Task 4).
    $allowed = ['MoveSettingLinesTest.php', 'PolicySettingsTest.php', 'ModuleOffTest.php', 'PolicySettingsPageTest.php', 'SupersedeSettingTest.php'];
    $found = [];
    foreach (array_merge(glob(base_path('modules/*/Seeders/*.php')), glob(base_path('modules/*/tests/*/*.php'))) as $file) {
        if (str_contains(file_get_contents($file), 'new PolicySetting') && ! in_array(basename($file), $allowed, true)) {
            $found[] = $file;
        }
    }

    expect($found)->toBe([]);
});
