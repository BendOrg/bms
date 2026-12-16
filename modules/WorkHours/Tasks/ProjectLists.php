<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Modules\Register\Models\Group;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;

/** The open projects of the current groups, as the record form, the task list, the paper sheet and the board list them (#207). */
final class ProjectLists
{
    /**
     * The groups' projects that are neither completed nor withdrawn, by name, grouped by group id;
     * with their open tasks by name when $withTasks.
     *
     * @param  Collection<int, Group>  $groups
     * @return Collection<int|string, EloquentCollection<int, Project>>
     */
    public static function open(Collection $groups, bool $withTasks = true): Collection
    {
        $query = Project::query()
            ->whereNull('completed_at')
            ->whereNull('withdrawn_at')
            ->whereIn('group_id', $groups->pluck('id'));
        if ($withTasks) {
            $query->with(['tasks' => function (HasMany $tasks): void {
                /** @var HasMany<Task, Project> $tasks */
                $tasks->getQuery()->open()->orderBy('name');
            }]);
        }

        return $query->orderBy('name')->get()->groupBy('group_id');
    }
}
