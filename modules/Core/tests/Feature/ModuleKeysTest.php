<?php

use Illuminate\Console\Scheduling\Schedule;
use Modules\Core\Console\NightlyJobs;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Pages\PageSlots;
use Tests\Support\SourceScan;

/* A module key names a defined module wherever it is given, so a typo fails at boot, not when it is used (#137). */

it('refuses a page slot, or a nightly job, of a module nobody defined', function () {
    expect(fn () => app(PageSlots::class)->add('register.lot', 'workhuors', 'workhours::register.role-help'))
        ->toThrow(LogicException::class, "names the module 'workhuors'")
        ->and(fn () => NightlyJobs::add(app(Schedule::class), 'workhuors', 'wh:mint-periods', '00:15'))
        ->toThrow(LogicException::class, "names the module 'workhuors'");
});

it('refuses a module that requires one not defined before it, or one that is always on', function () {
    $modules = app(ModuleRegistry::class);

    expect(fn () => $modules->define(new ModuleDefinition('upper', 'Upper', 'For tests.', [], requires: ['base'])))
        ->toThrow(LogicException::class, "requires 'base', which is not defined before it")
        ->and(fn () => $modules->define(new ModuleDefinition('upper', 'Upper', 'For tests.', [], requires: ['register'])))
        ->toThrow(LogicException::class, "requires 'register', which is always on")
        ->and($modules->has('upper'))->toBeFalse();
});

it('gives every audited model the key of a defined module for the audit trail', function () {
    $modules = app(ModuleRegistry::class);
    $checked = 0;
    foreach (SourceScan::files(['modules/*/Models']) as $file) {
        $class = 'Modules\\'.str_replace(['modules/', '/', '.php'], ['', '\\', ''], $file);
        if (! class_exists($class) || ! property_exists($class, 'auditModule')) {
            continue;
        }
        $key = (new ReflectionProperty($class, 'auditModule'))->getDefaultValue();
        expect($modules->has((string) $key))->toBeTrue("{$class}::\$auditModule '{$key}' names no module.");
        $checked++;
    }

    expect($checked)->toBeGreaterThan(30);
});
