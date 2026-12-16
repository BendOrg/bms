<?php

namespace Modules\Core\Policies;

use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use LogicException;
use Modules\Core\Models\Policy;
use Modules\Core\Modules\ModuleRegistry;

/**
 * The settings policies that the modules declare in their service providers. row() makes a policy's
 * database row from its declaration the first time it is needed. SettingRegistry::forPolicy() lists the
 * settings that every version of a policy must hold.
 */
class PolicyRegistry
{
    /** @var array<string, PolicyDefinition> */
    private array $definitions = [];

    public function __construct(private readonly ModuleRegistry $modules) {}

    /** Throws on a key declared already and on a module nobody defined (#137). */
    public function declare(PolicyDefinition ...$definitions): void
    {
        foreach ($definitions as $definition) {
            if (isset($this->definitions[$definition->key])) {
                throw new LogicException("The policy '{$definition->key}' is already declared.");
            }
            $this->modules->mustHave($definition->module, "The policy '{$definition->key}'");
            $this->definitions[$definition->key] = $definition;
        }
    }

    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    public function find(string $key): PolicyDefinition
    {
        return $this->definitions[$key]
            ?? throw new InvalidArgumentException("'{$key}' is not a declared policy.");
    }

    /** @return array<string, PolicyDefinition> */
    public function all(): array
    {
        return $this->definitions;
    }

    public function row(string $key): Policy
    {
        $definition = $this->find($key);

        $existing = Policy::query()->where('key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            return Policy::create([
                'key' => $key,
                'kind' => Policy::SETTINGS,
                'title' => $definition->title,
                'description' => '',
                'signed_by' => $definition->signedBy,
                'module' => $definition->module,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request created the row first.
            return Policy::query()->where('key', $key)->firstOrFail();
        }
    }
}
