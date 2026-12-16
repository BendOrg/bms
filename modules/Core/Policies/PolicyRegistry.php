<?php

namespace Modules\Core\Policies;

use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use Modules\Core\Models\Policy;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;

/**
 * The settings policies that the modules declare in their service providers. row() makes a policy's
 * database row from its declaration the first time it is needed, and settingsOf() lists the settings
 * (declared in the SettingRegistry) that every version of the policy must hold.
 */
class PolicyRegistry
{
    /** @var array<string, PolicyDefinition> */
    private array $definitions = [];

    public function declare(PolicyDefinition ...$definitions): void
    {
        foreach ($definitions as $definition) {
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

    /** @return list<SettingDefinition> */
    public function settingsOf(string $key): array
    {
        return array_values(array_filter(
            app(SettingRegistry::class)->all(),
            fn (SettingDefinition $s) => $s->policy === $key,
        ));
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
