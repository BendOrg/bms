<?php

namespace Modules\Core\Modules;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Core\Events\ModuleSwitched;
use Modules\Core\Models\ModuleSwitch;

/**
 * Knows which modules exist and whether each is switched on. A module with no switch row is on.
 * The definitions live here, in a singleton; the switch states are read through ModuleStates,
 * which is scoped to one request or job (#147).
 */
class ModuleRegistry
{
    /** @var array<string, ModuleDefinition> */
    private array $definitions = [];

    public function __construct(private readonly Container $container) {}

    public function define(ModuleDefinition $definition): void
    {
        $this->definitions[$definition->key] = $definition;
    }

    /** @return array<string, ModuleDefinition> */
    public function all(): array
    {
        return $this->definitions;
    }

    /** True for a key nobody defined, so checks for Core and Register are harmless. */
    public function isOn(string $key): bool
    {
        if (! isset($this->definitions[$key])) {
            return true;
        }

        return ($this->states()[$key] ?? 'on') === 'on';
    }

    public function switchTo(string $key, bool $on, string $note): ModuleSwitch
    {
        $definition = $this->definitions[$key] ?? throw new InvalidArgumentException("There is no module \"{$key}\".");
        $note = trim($note);
        if ($note === '') {
            throw new InvalidArgumentException('Say why the module is being switched.');
        }
        if (mb_strlen($note) > 200) {
            throw new InvalidArgumentException('The note can be at most 200 characters.');
        }
        $this->refuseBreakingRequirements($definition, $on);

        $switch = new ModuleSwitch;
        $switch->forceFill([
            'module' => $key,
            'state' => $on ? 'on' : 'off',
            'note' => $note,
            'created_by' => Auth::id(),
        ]);
        $switch->moduleName = $definition->name;
        $switch->save();

        $this->forget();
        ModuleSwitched::dispatch($key, $on);

        return $switch;
    }

    /** A module stays off while one it requires is off, and on while one that requires it is on. */
    private function refuseBreakingRequirements(ModuleDefinition $definition, bool $on): void
    {
        if ($on) {
            foreach ($definition->requires as $required) {
                if (! $this->isOn($required)) {
                    $name = $this->definitions[$required]->name;
                    throw new InvalidArgumentException("{$definition->name} needs {$name}: switch {$name} on first.");
                }
            }

            return;
        }
        foreach ($this->definitions as $other) {
            if ($other->key !== $definition->key && in_array($definition->key, $other->requires, true) && $this->isOn($other->key)) {
                throw new InvalidArgumentException("{$other->name} needs {$definition->name}: switch {$other->name} off first.");
            }
        }
    }

    public function forget(): void
    {
        $this->container->make(ModuleStates::class)->forget();
    }

    /** @return array<string, string> */
    private function states(): array
    {
        // Resolved on each call, not kept: a singleton must not hold on to a scoped instance.
        return $this->container->make(ModuleStates::class)->all();
    }
}
