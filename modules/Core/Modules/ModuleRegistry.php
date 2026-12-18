<?php

namespace Modules\Core\Modules;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use LogicException;
use Modules\Core\Events\ModuleSwitched;
use Modules\Core\Models\ModuleSwitch;

/**
 * Knows which modules exist and whether each is switched on. A module with no switch row is on; Core and
 * Register (`switchable: false`) are always on. A key nobody defined is a mistake and throws (#137).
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
        if (isset($this->definitions[$definition->key])) {
            throw new LogicException("The module '{$definition->key}' is already defined.");
        }
        foreach ($definition->requires as $required) {
            // A module's provider comes after those of the modules it stands on (bootstrap/providers.php).
            if (! isset($this->definitions[$required]) || $required === $definition->key) {
                throw new LogicException("The module '{$definition->key}' requires '{$required}', which is not defined before it.");
            }
            if (! $this->definitions[$required]->switchable) {
                throw new LogicException("The module '{$definition->key}' requires '{$required}', which is always on: leave it out of requires.");
            }
        }
        foreach ($this->definitions as $other) {
            if ($other->code() === $definition->code()) {
                throw new LogicException("The module '{$definition->key}' takes the code '{$definition->code()}' of '{$other->key}'.");
            }
        }
        $this->definitions[$definition->key] = $definition;
    }

    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    /** Throws when no module has the key: a declaration that names a module names one that exists. */
    public function mustHave(string $key, string $what): void
    {
        if (! $this->has($key)) {
            throw new LogicException("{$what} names the module '{$key}', which is not defined.");
        }
    }

    /** @return array<string, ModuleDefinition> every module, Core, Groups and Register included, in the providers' order */
    public function all(): array
    {
        return $this->definitions;
    }

    /** @return array<string, ModuleDefinition> the modules that can be switched off */
    public function switchable(): array
    {
        return array_filter($this->definitions, fn (ModuleDefinition $d) => $d->switchable);
    }

    public function isOn(string $key): bool
    {
        $definition = $this->definitions[$key] ?? throw new LogicException("There is no module '{$key}'.");
        if (! $definition->switchable) {
            return true;
        }

        return ($this->states()[$key] ?? 'on') === 'on';
    }

    public function switchTo(string $key, bool $on, string $note): ModuleSwitch
    {
        $definition = $this->definitions[$key] ?? throw new InvalidArgumentException("There is no module \"{$key}\".");
        if (! $definition->switchable) {
            throw new InvalidArgumentException("{$definition->name} is always on.");
        }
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
