<?php

namespace Tests\Support;

use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\StarterGroups;

/**
 * Registers every ability the starter groups tick, on a fresh registry, so a test does not depend on
 * which modules are loaded or on what an earlier test registered.
 */
final class AbilityFixture
{
    public static function register(): AbilityRegistry
    {
        $registry = new AbilityRegistry;
        $keys = collect(StarterGroups::all())->pluck('abilities')->flatten()->unique();
        foreach ($keys as $key) {
            $registry->add(new AbilityDefinition($key, 'core', ucfirst(str_replace('-', ' ', $key)), 'Test ability.', false));
        }
        $registry->add(new AbilityDefinition('see-person', 'register', 'See a person', 'Object rule.', false, objectRule: true));
        app()->instance(AbilityRegistry::class, $registry);

        return $registry;
    }
}
