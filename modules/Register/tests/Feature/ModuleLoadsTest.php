<?php

use Modules\Core\Settings\SettingRegistry;

it('registers the register view namespace', function () {
    expect(view()->exists('register::contacts.show'))->toBeTrue();
});

it('registers the Register migrations path', function () {
    expect(app('migrator')->paths())->toContain(base_path('modules/Register/database/migrations'));
});

it('defines the wh.roles_owing policy setting', function () {
    $definition = app(SettingRegistry::class)->find('wh.roles_owing');

    expect($definition->module)->toBe('workhours')
        ->and($definition->kind)->toBe('text')
        ->and($definition->label)->toBe('Roles that owe work hours');
});
