<?php

namespace Modules\Core\Access;

use LogicException;

/**
 * Every ability a module declares in its service provider (AbilityDefinition), by key. The Access groups
 * page lists the ones that can be ticked for a group; an object rule (see a person, see a lot) is a Gate
 * that builds on them and is never ticked. Code asks Gate about abilities and never names a group.
 */
class AbilityRegistry
{
    /** @var array<string, AbilityDefinition> */
    private array $abilities = [];

    public function add(AbilityDefinition ...$abilities): void
    {
        foreach ($abilities as $ability) {
            if (isset($this->abilities[$ability->key])) {
                throw new LogicException("The ability '{$ability->key}' is already declared.");
            }
            $this->abilities[$ability->key] = $ability;
        }
    }

    public function get(string $key): ?AbilityDefinition
    {
        return $this->abilities[$key] ?? null;
    }

    /** @return list<AbilityDefinition> */
    public function all(): array
    {
        return array_values($this->abilities);
    }

    /** @return list<AbilityDefinition> */
    public function tickable(): array
    {
        return array_values(array_filter($this->abilities, fn (AbilityDefinition $a) => ! $a->objectRule));
    }

    /** @return list<AbilityDefinition> */
    public function forModule(string $module): array
    {
        return array_values(array_filter($this->abilities, fn (AbilityDefinition $a) => $a->module === $module));
    }
}
