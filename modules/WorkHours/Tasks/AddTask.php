<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;

/**
 * Lists a new task at once. A task added by someone who may manage the group is
 * approved as it is added; anyone else's goes to the convenors by email.
 */
class AddTask
{
    public function __construct(private readonly TaskNotifier $notifier) {}

    public function handle(Contact $by, Project $project, string $name, ?string $scope): Task
    {
        if ($by->access_level === AccessLevel::Auditor || $by->person === null || $by->person->withdrawn_at !== null) {
            throw new AuthorizationException('Only people on the register can add a task.');
        }

        $name = trim($name);
        $scope = $scope === null || trim($scope) === '' ? null : trim($scope);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the task a name.']);
        }

        $project->loadMissing('group');
        if ($project->completed_at !== null || $project->withdrawn_at !== null || $project->group->withdrawn_at !== null) {
            throw ValidationException::withMessages(['name' => 'This project is finished, so it takes no new tasks.']);
        }

        $approve = Gate::forUser($by)->allows('manage-group-tasks', $project->group);

        $task = DB::transaction(function () use ($by, $project, $name, $scope, $approve) {
            $task = new Task;
            $task->project_id = $project->id;
            $task->name = $name;
            $task->scope = $scope;
            $task->status = 'listed';
            $task->is_board = false;
            $task->added_by = $by->id;
            if ($approve) {
                $task->approved_by = $by->id;
                $task->approved_at = now();
            }
            $task->save();

            return $task;
        });

        // Inside a caller's transaction (recording hours on a new task), the mail waits until the
        // whole entry is saved, so a refused entry sends nothing. Outside one it goes at once.
        if (! $approve) {
            DB::afterCommit(fn () => $this->notifier->added($task));
        }

        return $task;
    }
}
