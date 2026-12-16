<?php

namespace Modules\Core\Modules;

/**
 * What a module declares about itself so it can be switched on and off (#75). Its abilities are
 * declared in the AbilityRegistry, which knows their module, so the central gate refuses them while it is off;
 * its menu items (Pages\Menu), page slots (Pages\PageSlots) and nightly jobs (Console\NightlyJobs) name it
 * too, and so go quiet with it. Its routes sit behind the `module:<key>` middleware.
 *
 * A module that stands on another switchable module requires it: it cannot be switched on while that one is
 * off, and that one cannot be switched off while it is on. Core and Register cannot be switched off and need
 * no mention.
 */
final class ModuleDefinition
{
    /**
     * @param  list<string>  $owns  what the module owns, in words, for the Modules page
     * @param  list<string>  $requires  keys of the switchable modules it stands on
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $description,
        public readonly array $owns,
        public readonly array $requires = [],
    ) {}
}
