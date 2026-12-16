<?php

use Modules\Core\Access\Access;
use Modules\Core\Models\ModuleSwitch;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Modules\ModuleStates;
use Modules\Core\TwoStep\TwoStepRule;
use Modules\WorkHours\Obligations\PeriodCalendar;

/*
 * What a service remembers for the current request lives in a scoped binding, so a queue worker that
 * serves many jobs in one process never answers with an earlier job's abilities or switches (#147).
 */

it('keeps Access, the two-step rule and the module switch states for one request or job', function (string $class) {
    $first = app($class);
    expect(app($class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app($class))->not->toBe($first);
})->with([Access::class, TwoStepRule::class, ModuleStates::class, PeriodCalendar::class]);

it('keeps the module definitions across jobs but reads the switches afresh', function () {
    $registry = app(ModuleRegistry::class);
    expect($registry->isOn('workhours'))->toBeTrue();

    // A switch written by another process: this one never called forget().
    $switch = new ModuleSwitch;
    $switch->forceFill(['module' => 'workhours', 'state' => 'off', 'note' => 'Made-up pause'])->save();
    expect($registry->isOn('workhours'))->toBeTrue();

    app()->forgetScopedInstances();

    expect(app(ModuleRegistry::class))->toBe($registry)
        ->and($registry->all())->toHaveKey('workhours')
        ->and($registry->isOn('workhours'))->toBeFalse();
});
