<?php

namespace Modules\WorkHours\Reports;

use Modules\Core\Values\Hours;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Obligations\Period;

/**
 * Hours that count in a period, added up per group and by Bend's tree as it stands on the day the report runs:
 * a focus group's total is its own hours plus its teams', the committee's the sum of its teams'. It names no person.
 */
final class HoursByGroup
{
    /**
     * @return list<array{group: string, depth: int, own: Hours, total: Hours}> in tree order; a group appears when
     *                                                                          it or one of its teams has hours
     */
    public static function for(Period $p): array
    {
        /** @var array<int, Group> $groups */
        $groups = [];
        /** @var array<int, Hours> $own */
        $own = [];
        /** @var array<int, Hours> $total */
        $total = [];

        $entries = PeriodEntries::query($p)->with('task.project.group.parent.parent')->get();
        foreach ($entries as $entry) {
            if ($entry->task === null || ! $entry->task->counts()) {
                continue;
            }
            $group = $entry->task->project->group;
            $hours = $entry->hoursValue();
            $groups[$group->id] = $group;
            $own[$group->id] = ($own[$group->id] ?? Hours::zero())->plus($hours);
            $total[$group->id] = ($total[$group->id] ?? Hours::zero())->plus($hours);
            if ($group->kind === 'team' && $group->parent !== null) {
                $groups[$group->parent->id] = $group->parent;
                $total[$group->parent->id] = ($total[$group->parent->id] ?? Hours::zero())->plus($hours);
            }
        }

        $rows = [];
        foreach (Groups::inTreeOrder($groups) as $group) {
            $depth = 0;
            for ($up = $group->parent; $up !== null; $up = $up->parent) {
                $depth++;
            }
            $rows[] = [
                'group' => $group->label(),
                'depth' => $depth,
                'own' => $own[$group->id] ?? Hours::zero(),
                'total' => $total[$group->id],
            ];
        }

        return $rows;
    }
}
