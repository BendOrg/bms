<?php

namespace Modules\Core\Settings;

use InvalidArgumentException;
use LogicException;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Policies\PolicyRegistry;

/**
 * Every module registers the settings it owns here, from its service provider.
 */
class SettingRegistry
{
    /** @var array<string, SettingDefinition> */
    private array $definitions = [];

    /** @var array<string, string> made-up values for seeded test sites, by setting key */
    private array $demoValues = [];

    public function __construct(private readonly PolicyRegistry $policies, private readonly ModuleRegistry $modules) {}

    /** Throws on a key defined already, a policy nobody declared and a module nobody defined (#137). */
    public function define(SettingDefinition ...$definitions): void
    {
        foreach ($definitions as $definition) {
            if (isset($this->definitions[$definition->key])) {
                throw new LogicException("The setting '{$definition->key}' is already defined.");
            }
            $this->modules->mustHave($definition->module, "The setting '{$definition->key}'");
            if (! $this->policies->has($definition->policy)) {
                throw new InvalidArgumentException("Setting '{$definition->key}' names policy '{$definition->policy}', which is not declared.");
            }
            $this->definitions[$definition->key] = $definition;
        }
    }

    /**
     * The made-up value of each of the module's settings that the seeders put in a policy's first version on
     * a test site (PolicySeeding). Production never sees them: seeders refuse to run there.
     *
     * @param  array<string, string>  $values  setting key => value
     */
    public function demoValues(array $values): void
    {
        foreach ($values as $key => $value) {
            if (! isset($this->definitions[$key])) {
                throw new InvalidArgumentException("A made-up value for '{$key}', which is not a defined policy setting.");
            }
            $this->demoValues[$key] = $value;
        }
    }

    /** The made-up value of a setting, or null when its module gave none. */
    public function demoValue(string $key): ?string
    {
        return $this->demoValues[$key] ?? null;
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
