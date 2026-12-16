<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Modules\ModuleRegistry;

/**
 * Lists the abilities that no current access group holds, such as those of a module deployed after go-live:
 * the starter groups got their ticks when the site was made, and nothing ticks a later ability for anybody.
 * It changes nothing. Granting stays with a system admin, who ticks each ability for the right groups on the
 * Access groups page (docs/operations.md, "A new module's abilities"). Safe to run any time.
 */
class UnheldAbilities extends Command
{
    protected $signature = 'bms:unheld-abilities';

    protected $description = 'List the abilities no current access group holds (changes nothing)';

    public function handle(AbilityRegistry $abilities, ModuleRegistry $modules): int
    {
        $held = AccessGroupAbility::query()->current()
            ->whereIn('access_group_id', AccessGroup::query()->current()->select('id'))
            ->distinct()->pluck('ability')->all();

        $rows = [];
        foreach ($abilities->tickable() as $ability) {
            if (! in_array($ability->key, $held, true)) {
                $rows[] = [
                    $ability->key,
                    $ability->label,
                    $ability->module.($modules->isOn($ability->module) ? '' : ' (switched off)'),
                    implode(', ', $abilities->starterGroupsOf($ability->key)) ?: '-',
                ];
            }
        }

        if ($rows === []) {
            $this->info('Every ability is held by at least one current access group.');

            return self::SUCCESS;
        }

        $this->line('No current access group holds these abilities, so only system admins have them. A system admin ticks them for the right groups on the Access groups page; this command changes nothing.');
        $this->table(['Ability', 'Label', 'Module', 'Starter groups on a new site'], $rows);

        return self::SUCCESS;
    }
}
