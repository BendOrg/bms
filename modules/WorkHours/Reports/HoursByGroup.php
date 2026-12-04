<?php

namespace Modules\WorkHours\Reports;

use Modules\WorkHours\Obligations\Period;

/**
 * Hours that count in a period, added up per group. It names no person.
 */
final class HoursByGroup
{
    /** @return array<string, float> group label => hours, in group order */
    public static function for(Period $p): array
    {
        $groups = [];
        $entries = PeriodEntries::query($p)->with('task.project.group.parent')->get();
        foreach ($entries as $entry) {
            if ($entry->task === null || ! $entry->task->counts()) {
                continue;
            }
            $label = $entry->task->project->group->label();
            $groups[$label] = ($groups[$label] ?? 0.0) + (float) $entry->hours;
        }
        ksort($groups);

        return array_map(fn (float $hours): float => round($hours, 2), $groups);
    }
}
