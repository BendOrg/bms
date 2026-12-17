<?php

use Carbon\CarbonImmutable;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Register\Api\MoveInChecks;

it('asks the modules that are switched on whether a move-in may go ahead, and gives the first reason (#130)', function () {
    $checks = new MoveInChecks(app(ModuleRegistry::class));
    $checks->add('workhours', fn (CarbonImmutable $day) => $day->toDateString() < '2027-01-01' ? 'Too early for work hours' : null);
    // Core is always on, so its check is asked whatever is switched off.
    $checks->add('core', fn (CarbonImmutable $day) => 'Never');

    expect($checks->problemOn(CarbonImmutable::parse('2026-06-01')))->toBe('Too early for work hours')
        ->and($checks->problemOn(CarbonImmutable::parse('2027-06-01')))->toBe('Never');

    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');
    expect($checks->problemOn(CarbonImmutable::parse('2026-06-01')))->toBe('Never')
        ->and((new MoveInChecks(app(ModuleRegistry::class)))->problemOn(CarbonImmutable::parse('2026-06-01')))->toBeNull();
});

it('refuses a move-in check of a module nobody defined (#137)', function () {
    expect(fn () => (new MoveInChecks(app(ModuleRegistry::class)))->add('workhuors', fn (CarbonImmutable $day) => null))
        ->toThrow(LogicException::class, "names the module 'workhuors'");
});
