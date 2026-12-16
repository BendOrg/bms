<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Register\Register\MoveInChecks;

uses(RefreshDatabase::class);

it('asks the modules that are switched on whether a move-in may go ahead, and gives the first reason (#130)', function () {
    $checks = new MoveInChecks;
    $checks->add('workhours', fn (CarbonImmutable $day) => $day->toDateString() < '2027-01-01' ? 'Too early for work hours' : null);
    $checks->add('other', fn (CarbonImmutable $day) => 'Never');

    expect($checks->problemOn(CarbonImmutable::parse('2026-06-01')))->toBe('Too early for work hours')
        ->and($checks->problemOn(CarbonImmutable::parse('2027-06-01')))->toBe('Never');

    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');
    expect($checks->problemOn(CarbonImmutable::parse('2026-06-01')))->toBe('Never')
        ->and((new MoveInChecks)->problemOn(CarbonImmutable::parse('2026-06-01')))->toBeNull();
});
