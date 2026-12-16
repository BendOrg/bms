<?php

namespace Modules\Core\Access;

use LogicException;
use Modules\Core\Modules\ModuleRegistry;

/**
 * Every ability a module declares in its service provider (AbilityDefinition), by key. The Access groups
 * page lists the ones that can be ticked for a group; an object rule (see a person, see a lot) is a Gate
 * that builds on them and is never ticked. Code asks Gate about abilities and never names a group.
 */
class AbilityRegistry
{
    /** @var array<string, AbilityDefinition> */
    private array $abilities = [];

    /** @var array<string, list<string>> ability => the starter groups that tick it on a new BMS */
    private array $starterTicks = [];

    /** @param  ModuleRegistry|null  $modules  checks each ability's module exists; a bare registry in a unit test has none */
    public function __construct(private readonly ?ModuleRegistry $modules = null) {}

    public function add(AbilityDefinition ...$abilities): void
    {
        foreach ($abilities as $ability) {
            if (isset($this->abilities[$ability->key])) {
                throw new LogicException("The ability '{$ability->key}' is already declared.");
            }
            $this->modules?->mustHave($ability->module, "The ability '{$ability->key}'");
            $this->abilities[$ability->key] = $ability;
        }
    }

    /**
     * Which of the starter groups (StarterGroups) tick each of the module's abilities when a new BMS makes
     * them. Only a new site's groups get these ticks: on a running site a system admin ticks a new ability
     * on the Access groups page (php artisan bms:unheld-abilities lists the ones nobody holds yet).
     *
     * @param  array<string, list<string>>  $ticks  ability key => starter group keys
     */
    public function starterTicks(array $ticks): void
    {
        foreach ($ticks as $key => $groups) {
            $ability = $this->abilities[$key] ?? throw new LogicException("Starter ticks for '{$key}', which is not declared.");
            if ($ability->objectRule) {
                throw new LogicException("'{$key}' is an object rule; it is never ticked.");
            }
            if (isset($this->starterTicks[$key])) {
                throw new LogicException("The starter ticks of '{$key}' are already given.");
            }
            $this->starterTicks[$key] = $groups;
        }
    }

    /** @return list<string> the starter groups that tick the ability on a new BMS */
    public function starterGroupsOf(string $key): array
    {
        return $this->starterTicks[$key] ?? [];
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
