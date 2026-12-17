<?php

namespace Modules\Register\Occupancy;

use Carbon\CarbonInterface;
use Closure;
use Modules\Core\Modules\ModuleRegistry;

/**
 * What other modules need before someone can move in on a date. A module adds its check from its service
 * provider (Work hours: the policy setting that says which roles owe hours); a check returns why the move-in
 * cannot go ahead, or null. Only modules that are switched on are asked, in the order they were added.
 */
class MoveInChecks
{
    public function __construct(private readonly ModuleRegistry $modules) {}

    /** @var list<array{module: string, check: Closure(CarbonInterface): ?string}> */
    private array $checks = [];

    /** @param  Closure(CarbonInterface): ?string  $check  gets the Bend local moving-in day */
    public function add(string $module, Closure $check): void
    {
        $this->checks[] = ['module' => $module, 'check' => $check];
    }

    /** The first reason a move-in on the day cannot go ahead, or null. */
    public function problemOn(CarbonInterface $movedIn): ?string
    {
        foreach ($this->checks as $c) {
            if ($this->modules->isOn($c['module']) && ($problem = ($c['check'])($movedIn)) !== null) {
                return $problem;
            }
        }

        return null;
    }
}
