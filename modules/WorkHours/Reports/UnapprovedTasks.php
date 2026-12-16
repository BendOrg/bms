<?php

namespace Modules\WorkHours\Reports;

use Carbon\CarbonImmutable;
use Modules\Core\Values\Hours;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Tasks\TaskStatus;

/**
 * Hours recorded in a period against tasks nobody has approved. It names no person.
 */
final class UnapprovedTasks
{
    /**
     * Declined and withdrawn tasks are left out: their hours do not count.
     *
     * @return array{total: float, tasks: list<array{task: Task, group: string, project: string, added: CarbonImmutable, hours: float, people: int}>}
     */
    public static function for(Period $p): array
    {
        $entries = PeriodEntries::query($p)
            ->whereHas('task', fn ($task) => $task->whereNull('approved_at')->where('status', '!=', TaskStatus::Declined)->whereNull('withdrawn_at'))
            ->with('task.project.group.parent')
            ->orderBy('id')
            ->get()
            ->groupBy('task_id');

        $tasks = [];
        foreach ($entries as $rows) {
            $task = $rows->first()->task;
            $tasks[] = [
                'task' => $task,
                'group' => $task->project->group->label(),
                'project' => $task->project->name,
                'added' => CarbonImmutable::instance($task->created_at),
                'hours' => Hours::sum($rows->map(fn (Entry $e): Hours => $e->hoursValue()))->toFloat(),
                'people' => $rows->pluck('worker_contact_id')->unique()->count(),
            ];
        }
        usort($tasks, fn (array $a, array $b): int => [$a['group'], $a['project'], $a['task']->name, $a['task']->id]
            <=> [$b['group'], $b['project'], $b['task']->name, $b['task']->id]);

        return ['total' => Hours::sum(array_map(fn (array $t): Hours => Hours::fromFloat($t['hours']), $tasks))->toFloat(), 'tasks' => $tasks];
    }
}
