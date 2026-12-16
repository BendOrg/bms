<?php

use Illuminate\Support\Facades\Validator;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingValueRules;
use Tests\TestCase;

uses(TestCase::class);

function svrPasses(SettingDefinition $definition, ?string $value): bool
{
    return Validator::make(['value' => $value], ['value' => SettingValueRules::rules($definition)])->passes();
}

it('takes a number written plainly, and no sign or exponent (#172)', function () {
    $d = new SettingDefinition('core.x', 'core', 'X', 'number', policy: 'bms-application');

    expect(svrPasses($d, '0'))->toBeTrue()
        ->and(svrPasses($d, '16'))->toBeTrue()
        ->and(svrPasses($d, '2.5'))->toBeTrue()
        ->and(svrPasses($d, ''))->toBeTrue()
        ->and(svrPasses($d, '-5'))->toBeFalse()
        ->and(svrPasses($d, '1e3'))->toBeFalse()
        ->and(svrPasses($d, '0x1A'))->toBeFalse()
        ->and(svrPasses($d, '.5'))->toBeFalse();
});

it('keeps a number or an amount between its bounds (#172)', function () {
    $months = new SettingDefinition('core.x', 'core', 'X', 'number', policy: 'bms-application', min: 1, max: 12);
    $rate = new SettingDefinition('core.y', 'core', 'Y', 'money', policy: 'bms-application', max: 500);
    $offset = new SettingDefinition('core.z', 'core', 'Z', 'number', policy: 'bms-application', min: -10);

    expect(svrPasses($months, '1'))->toBeTrue()
        ->and(svrPasses($months, '12'))->toBeTrue()
        ->and(svrPasses($months, '0'))->toBeFalse()
        ->and(svrPasses($months, '13'))->toBeFalse()
        ->and(svrPasses($months, ''))->toBeTrue()
        ->and(svrPasses($rate, '500.00'))->toBeTrue()
        ->and(svrPasses($rate, '500.01'))->toBeFalse()
        ->and(svrPasses($offset, '-10'))->toBeTrue()
        ->and(svrPasses($offset, '-11'))->toBeFalse();
});

it('refuses bounds on a kind that is not a number or money, or bounds the wrong way round (#172)', function () {
    expect(fn () => new SettingDefinition('core.x', 'core', 'X', 'text', policy: 'bms-application', min: 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SettingDefinition('core.x', 'core', 'X', 'number', policy: 'bms-application', min: 5, max: 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SettingDefinition('core.x', 'core', 'X', 'yesno', policy: 'bms-application', blank: 'none'))->toThrow(InvalidArgumentException::class);
});
