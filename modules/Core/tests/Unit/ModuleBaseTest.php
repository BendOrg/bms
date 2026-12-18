<?php

/*
 * The module base (#137): every provider extends ModuleServiceProvider, Core, Groups and Register are defined
 * modules that are always on (#365), and every registry refuses a key given twice and a module nobody defined.
 */

use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Modules\ModuleServiceProvider;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Privacy\BasePersonalData;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Tests\TestCase;

uses(TestCase::class);

it('makes every module provider in bootstrap/providers.php extend the base, with its folder as its key', function () {
    $found = 0;
    foreach (require base_path('bootstrap/providers.php') as $provider) {
        if (! str_starts_with($provider, 'Modules\\')) {
            continue;
        }
        $found++;
        $folder = explode('\\', $provider)[1];
        expect(is_subclass_of($provider, ModuleServiceProvider::class))->toBeTrue("{$provider} does not extend ModuleServiceProvider.")
            ->and($provider::KEY)->toBe(strtolower($folder));
    }
    expect($found)->toBeGreaterThanOrEqual(3);
});

it('defines Core, Groups and Register as modules that are always on and cannot be switched', function () {
    $modules = app(ModuleRegistry::class);

    expect(array_slice(array_keys($modules->all()), 0, 3))->toBe(['core', 'groups', 'register'])
        ->and($modules->all()['core']->switchable)->toBeFalse()
        ->and($modules->all()['groups']->switchable)->toBeFalse()
        ->and($modules->all()['register']->switchable)->toBeFalse()
        ->and(array_keys($modules->switchable()))->not->toContain('core', 'groups', 'register')
        ->and($modules->isOn('core'))->toBeTrue()
        ->and(fn () => $modules->switchTo('groups', false, 'No'))->toThrow(InvalidArgumentException::class, 'always on')
        ->and(fn () => $modules->switchTo('register', false, 'No'))->toThrow(InvalidArgumentException::class, 'always on');
});

it('refuses a module key or code given twice', function () {
    $modules = app(ModuleRegistry::class);

    expect(fn () => $modules->define(new ModuleDefinition('workhours', 'Again', 'x', [])))->toThrow(LogicException::class, 'already defined')
        ->and(fn () => $modules->define(new ModuleDefinition('other', 'Other', 'x', [], code: 'wh')))->toThrow(LogicException::class, 'code');
});

it('refuses a policy key given twice and a policy of no module', function () {
    $policies = app(PolicyRegistry::class);

    expect(fn () => $policies->declare(new PolicyDefinition('bms-application', 'core', 'Again')))->toThrow(LogicException::class, 'already declared')
        ->and(fn () => $policies->declare(new PolicyDefinition('made-up', 'nope', 'Made up')))->toThrow(LogicException::class, "module 'nope'");
});

it('refuses a setting key given twice and a setting of no module', function () {
    $settings = app(SettingRegistry::class);

    expect(fn () => $settings->define(new SettingDefinition('core.roll_keep_years', 'core', 'Again', 'number', policy: 'bms-application')))->toThrow(LogicException::class, 'already defined')
        ->and(fn () => $settings->define(new SettingDefinition('core.made_up', 'wh', 'X', 'number', policy: 'bms-application')))->toThrow(LogicException::class, "module 'wh'");
});

it('refuses an ability of no module', function () {
    expect(fn () => app(AbilityRegistry::class)->add(new AbilityDefinition('made-up-ability', 'nope', 'X', 'x', false)))
        ->toThrow(LogicException::class, "module 'nope'");
});

it('refuses personal data of no module', function () {
    $data = new class extends BasePersonalData
    {
        public function module(): string
        {
            return 'nope';
        }

        public function references(): array
        {
            return [];
        }
    };

    expect(fn () => app(PersonalDataRegistry::class)->add($data))->toThrow(LogicException::class, "module 'nope'");
});

it('merges a module\'s config/<key>.php under its key from the base, and git keeps that file (#148)', function () {
    expect((string) file_get_contents(base_path('modules/Register/RegisterServiceProvider.php')))->not->toContain('mergeConfigFrom')
        ->and(config('register.owner_lookups_per_day'))->not->toBeNull();

    $rules = array_filter(array_map('trim', file(base_path('.gitignore')) ?: []), fn (string $line) => str_contains($line, 'config.php') && ! str_starts_with($line, '#'));
    foreach ($rules as $rule) {
        expect($rule)->toStartWith('/For Carsten/');
    }
});
