<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;

/** The open projects of the current groups, as the record form, the task list, the paper sheet and the board list them (#207). */
final class ProjectLists
{
    /**
     * The groups' projects that are neither completed nor withdrawn, by name, grouped by group id;
     * with their open tasks by name when $withTasks, and their jobs on the board still to be done when $withJobs:
     * for a page that shows a group's work (#445). $recordableBy is for the page that records hours: the jobs that person
     * took are among the tasks (#476).
     *
     * @param  Collection<int, Group>  $groups
     * @return Collection<int|string, EloquentCollection<int, Project>>
     */
    public static function open(Collection $groups, bool $withTasks = true, bool $withJobs = false, ?Contact $recordableBy = null): Collection
    {
        $query = Project::query()
            ->whereNull('completed_at')
            ->whereNull('withdrawn_at')
            ->whereIn('group_id', $groups->pluck('id'));
        if ($withTasks) {
            $query->with(['tasks' => function (HasMany $tasks) use ($recordableBy): void {
                /** @var HasMany<Task, Project> $tasks */
                ($recordableBy !== null ? $tasks->getQuery()->recordableBy($recordableBy) : $tasks->getQuery()->open())->orderBy('name');
            }]);
        }

        if ($withJobs) {
            $query->with(['boardTasks' => function (HasMany $tasks): void {
                /** @var HasMany<Task, Project> $tasks */
                $tasks->getQuery()->jobToDo()->with('boardJob')->orderBy('name');
            }]);
        }

        return $query->orderBy('name')->get()->groupBy('group_id');
    }
}
