<?php

namespace Modules\Core\Modules;

/**
 * What a module declares about itself so it can be switched on and off (#75).
 */
final class ModuleDefinition
{
    /**
     * @param  list<string>  $owns  what the module owns, in words, for the Modules page
     * @param  list<string>  $abilities  gate abilities refused while the module is off
     * @param  list<array{label: string, href: string, ability: ?string, pattern: ?string}>  $menu
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $description,
        public readonly array $owns,
        public readonly array $abilities,
        public readonly array $menu,
    ) {}
}
