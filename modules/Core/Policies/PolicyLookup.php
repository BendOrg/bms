<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Modules\ModuleRegistry;

/**
 * Finds the policy a page is about. A settings policy whose module is switched off, and a key nobody declared,
 * are "not found", like every other part of a switched-off module.
 */
class PolicyLookup
{
    public function __construct(private readonly PolicyRegistry $registry, private readonly ModuleRegistry $modules) {}

    /** The policy for a key, or 404. A declared settings policy with no row yet comes back unsaved, with no versions. */
    public function find(string $key): Policy
    {
        if (str_starts_with($key, 'doc-')) {
            return Policy::query()->where('key', $key)->where('kind', Policy::DOCUMENT)->firstOrFail();
        }
        abort_unless($this->registry->has($key), 404);

        $definition = $this->registry->find($key);
        abort_unless($this->modules->isOn($definition->module), 404);

        return Policy::query()->where('key', $key)->first() ?? $this->blank($key);
    }

    /** The saved row, made if it is a declared settings policy that has none yet. For writes. */
    public function save(Policy $policy): Policy
    {
        return $policy->exists ? $policy : $this->registry->row($policy->key);
    }

    public function version(Policy $policy, int|string $number): PolicyVersion
    {
        abort_unless($policy->exists, 404);

        return $policy->versions()->where('number', (int) $number)->firstOrFail();
    }

    /** Settings policies of switched-on modules, by module and title, then document policies by title. */
    public function listed(): array
    {
        $saved = Policy::query()->get()->keyBy('key');
        $settings = [];
        foreach ($this->registry->all() as $definition) {
            if ($this->modules->isOn($definition->module)) {
                $settings[] = $saved->get($definition->key) ?? $this->blank($definition->key);
            }
        }
        usort($settings, fn (Policy $a, Policy $b) => [$a->module, $a->title] <=> [$b->module, $b->title]);

        $documents = $saved->where('kind', Policy::DOCUMENT)->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return array_merge($settings, $documents);
    }

    private function blank(string $key): Policy
    {
        $definition = $this->registry->find($key);

        return new Policy([
            'key' => $key,
            'kind' => Policy::SETTINGS,
            'title' => $definition->title,
            'description' => '',
            'signed_by' => $definition->signedBy,
            'module' => $definition->module,
        ]);
    }
}
