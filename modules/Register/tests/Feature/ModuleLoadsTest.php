<?php

it('registers the register view namespace', function () {
    $hints = app('view')->getFinder()->getHints();

    expect($hints)->toHaveKey('register')
        ->and($hints['register'])->toContain(base_path('modules/Register/resources/views'));
});

it('registers the Register migrations path', function () {
    expect(app('migrator')->paths())->toContain(base_path('modules/Register/database/migrations'));
});

it('defines the wh.roles_owing policy setting', function () {
    $definition = app(Modules\Core\Settings\SettingRegistry::class)->find('wh.roles_owing');

    expect($definition->module)->toBe('register')
        ->and($definition->kind)->toBe('text')
        ->and($definition->label)->toBe('Roles that owe work hours');
});
