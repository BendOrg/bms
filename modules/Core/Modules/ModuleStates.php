<?php

namespace Modules\Core\Modules;

use Modules\Core\Models\ModuleSwitch;

/**
 * The newest switch state of each module, read once per request or job. Bound as scoped, apart from
 * the module definitions (a singleton in ModuleRegistry), so a long-running worker never answers with
 * a state read for an earlier job (#147).
 */
class ModuleStates
{
    /** @var array<string, string>|null */
    private ?array $states = null;

    /** @return array<string, string> newest state per module that has a switch row */
    public function all(): array
    {
        if ($this->states === null) {
            $newest = ModuleSwitch::query()->selectRaw('max(id)')->groupBy('module');
            $this->states = ModuleSwitch::query()->whereIn('id', $newest)->pluck('state', 'module')->all();
        }

        return $this->states;
    }

    public function forget(): void
    {
        $this->states = null;
    }
}
