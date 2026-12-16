<?php

use Modules\Core\Security\SecurityConfig;

/*
 * The register's technical limits live in its own config file, merged under its key by its provider (#148).
 */

it('reads its limits from its own config file, merged under the module key', function () {
    expect(config('register.owner_lookups_per_day'))->toBe(10)
        ->and(SecurityConfig::intAt('register.owner_lookups_per_day'))->toBe(10)
        ->and(config('bms.owner_lookups_per_day'))->toBeNull();
});

it('stops with a clear message when the limit is missing', function () {
    config(['register.owner_lookups_per_day' => null]);

    expect(fn () => SecurityConfig::intAt('register.owner_lookups_per_day'))
        ->toThrow(RuntimeException::class, 'Config register.owner_lookups_per_day is missing.');
});
