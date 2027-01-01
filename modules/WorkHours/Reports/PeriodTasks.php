<?php

namespace Modules\WorkHours\Reports;

use Modules\Core\Values\Hours;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\Period;

/**
 * Every task a period's hours were done on and count for, under the committee or focus group it belongs to (a team's parent).
 * Staff read it to find an entry and move it; it names nobody.
 */
final class PeriodTasks
{
    /**
     * The heads (a team's parent group, else the group itself) with their tasks: heads most hours first (tree
     * order between equals), tasks in a head by team, project and name, alphabetically, whatever the case.
     *
     * @return list<array{id: int, head: string, total: Hours, tasks: list<array{task: Task, place: string, path: string, hours: Hours, entries: int}>}>
     */
    public static function for(Period $p): array
    {
        /** @var array<int, Hours> $hoursByTask */
        $hoursByTask = [];
        /** @var array<int, int> $countByTask */
        $countByTask = [];
        foreach (PeriodEntries::query($p)->get(['id', 'task_id', 'hours']) as $entry) {
            $hoursByTask[$entry->task_id] = ($hoursByTask[$entry->task_id] ?? Hours::zero())->plus($entry->hoursValue());
            $countByTask[$entry->task_id] = ($countByTask[$entry->task_id] ?? 0) + 1;
        }
        /** @var array<int, Task> $taskById */
        $taskById = Task::query()->with('project.group.parent.parent')->findMany(array_keys($hoursByTask))->keyBy('id')->all();

        /** @var array<int, Group> $heads */
        $heads = [];
        /** @var array<int, list<array{task: Task, place: string, path: string, hours: Hours, entries: int}>> $tasks */
        $tasks = [];
        /** @var array<int, Hours> $totals */
        $totals = [];
        foreach ($taskById as $id => $task) {
            // Hours on a declined or withdrawn task do not count, as in the GM summary (HoursByGroup).
            if (! $task->counts()) {
                continue;
            }
            $group = $task->project->group;
            $head = self::headOf($group);
            $heads[$head->id] = $head;
            $totals[$head->id] = ($totals[$head->id] ?? Hours::zero())->plus($hoursByTask[$id]);
            $tasks[$head->id][] = [
                'task' => $task,
                // Below its heading: the team (if any) and the project; the heading names the group (#417).
                'place' => $place = implode(' › ', [...($group->is($head) ? [] : [$group->name]), $task->project->name]),
                'path' => $place.' › '.$task->name,
                'hours' => $hoursByTask[$id],
                'entries' => $countByTask[$id],
            ];
        }

        $order = [];
        foreach (Groups::inTreeOrder($heads) as $i => $head) {
            $order[$head->id] = $i;
        }
        $ids = array_keys($heads);
        usort($ids, fn (int $a, int $b): int => [$totals[$b]->hundredths, $order[$a]] <=> [$totals[$a]->hundredths, $order[$b]]);

        $rows = [];
        foreach ($ids as $id) {
            $list = $tasks[$id];
            usort($list, self::byPath(...));
            $rows[] = ['id' => $id, 'head' => $heads[$id]->label(), 'total' => $totals[$id], 'tasks' => $list];
        }

        return $rows;
    }

    /**
     * Step by step along the path, so a team's or a project's tasks stay together.
     *
     * @param  array{task: Task, place: string, path: string}  $a
     * @param  array{task: Task, place: string, path: string}  $b
     */
    private static function byPath(array $a, array $b): int
    {
        $one = explode(' › ', $a['path']);
        $other = explode(' › ', $b['path']);
        foreach ($one as $i => $step) {
            $order = strnatcasecmp($step, $other[$i] ?? '');
            if ($order !== 0) {
                return $order;
            }
        }

        return [count($one), $a['task']->id] <=> [count($other), $b['task']->id];
    }

    /** The group a task is listed under: a team's focus group (or the committee), else the group itself. */
    public static function headOf(Group $group): Group
    {
        return $group->kind === 'team' && $group->parent !== null ? $group->parent : $group;
    }
}
