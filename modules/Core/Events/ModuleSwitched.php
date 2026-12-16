<?php

namespace Modules\Core\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A module was switched on or off (ModuleRegistry::switchTo). $module is the module's key. Dispatched after
 * the switch is saved and the registry has forgotten the old states, so isOn() already gives the new one.
 */
final class ModuleSwitched
{
    use Dispatchable;

    public function __construct(
        public readonly string $module,
        public readonly bool $on,
    ) {}
}
