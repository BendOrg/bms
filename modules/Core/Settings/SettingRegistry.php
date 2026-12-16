<?php

namespace Modules\Core\Settings;

use InvalidArgumentException;
use Modules\Core\Policies\PolicyRegistry;

/**
 * Every module registers the settings it owns here, from its service provider.
 */
class SettingRegistry
{
    /** @var array<string, SettingDefinition> */
    private array $definitions = [];

    public function __construct(private readonly PolicyRegistry $policies) {}

    public function define(SettingDefinition ...$definitions): void
    {
        foreach ($definitions as $definition) {
            if (! $this->policies->has($definition->policy)) {
                throw new InvalidArgumentException("Setting '{$definition->key}' names policy '{$definition->policy}', which is not declared.");
            }
            $this->definitions[$definition->key] = $definition;
        }
    }

    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    public function find(string $key): SettingDefinition
    {
        return $this->definitions[$key]
            ?? throw new InvalidArgumentException("'{$key}' is not a defined policy setting.");
    }

    /**
     * @return array<string, SettingDefinition>
     */
    public function all(): array
    {
        return $this->definitions;
    }

    /**
     * The settings every version of a policy must hold, in definition order.
     *
     * @return list<SettingDefinition>
     */
    public function forPolicy(string $policyKey): array
    {
        return array_values(array_filter($this->definitions, fn (SettingDefinition $s) => $s->policy === $policyKey));
    }

    /**
     * @return array<string, list<SettingDefinition>> by module, in definition order
     */
    public function byModule(): array
    {
        $grouped = [];
        foreach ($this->definitions as $definition) {
            $grouped[$definition->module][] = $definition;
        }
        ksort($grouped);

        return $grouped;
    }
}
