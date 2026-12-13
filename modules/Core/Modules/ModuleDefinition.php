<?php

namespace Modules\Core\Modules;

/**
 * What a module declares about itself so it can be switched on and off (#75). Its abilities are
 * declared in the AbilityRegistry, which knows their module, so the central gate refuses them while it is off.
 */
final class ModuleDefinition
{
    /**
     * @param  list<string>  $owns  what the module owns, in words, for the Modules page
     * @param  list<array{label: string, href: string, ability: ?string, pattern: ?string}>  $menu
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $description,
        public readonly array $owns,
        public readonly array $menu,
    ) {}
}
