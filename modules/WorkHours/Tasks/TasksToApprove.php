<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Task;

/**
 * The open tasks not yet approved that the viewer may approve: the Task lists page's "Not yet approved" section,
 * and the home page's tasks to approve (#396), read the same way so the two never disagree.
 */
final class TasksToApprove
{
    public function __construct(private readonly Groups $groups) {}

    /**
     * @param  ?Collection<int, Group>  $managed  the current groups whose tasks the viewer manages, when the caller has worked them out already
     * @return Collection<int, Task> oldest first, each with its project's group (and that group's parent)
     */
    public function for(Contact $viewer, ?Collection $managed = null): Collection
    {
        $managed ??= $this->groups->currentInTreeOrder()->filter(fn (Group $group) => Gate::forUser($viewer)->allows('manage-group-tasks', $group));

        // Under a withdrawn group only the Treasurer and Secretary are left to settle the tasks (the gate says who).
        return Task::query()->open()
            ->whereNull('approved_at')
            ->whereHas('project', fn ($query) => $query->where(fn ($where) => $where
                ->whereIn('group_id', $managed->pluck('id'))
                ->orWhereHas('group', fn ($group) => $group->whereNotNull('withdrawn_at'))))
            ->with(['project.group.parent', 'addedBy'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Task $task) => $task->project->group->withdrawn_at === null
                || Gate::forUser($viewer)->allows('manage-group-tasks', $task->project->group))
            ->values();
    }
}
