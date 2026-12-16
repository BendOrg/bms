<?php

namespace Tests\Support;

use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;

/**
 * Registers every ability the starter groups tick, on a fresh registry and all as Core's, so a test does not
 * depend on which modules are switched on or on what an earlier test registered. The starter ticks are the
 * modules' own (AbilityRegistry::starterTicks).
 */
final class AbilityFixture
{
    public static function register(): AbilityRegistry
    {
        $loaded = app(AbilityRegistry::class);
        $registry = new AbilityRegistry;
        $ticks = [];
        foreach ($loaded->tickable() as $ability) {
            $groups = $loaded->starterGroupsOf($ability->key);
            if ($groups !== []) {
                $registry->add(new AbilityDefinition($ability->key, 'core', ucfirst(str_replace('-', ' ', $ability->key)), 'Test ability.', false));
                $ticks[$ability->key] = $groups;
            }
        }
        $registry->starterTicks($ticks);
        $registry->add(new AbilityDefinition('see-person', 'register', 'See a person', 'Object rule.', false, objectRule: true));
        app()->instance(AbilityRegistry::class, $registry);

        return $registry;
    }
}
