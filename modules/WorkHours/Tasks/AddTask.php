<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;

/**
 * Lists a new task at once. Whether it is approved as it is added is ApprovesOnAdd's
 * call (the policy decides for a member); a task left waiting goes to the group's convenors by email.
 */
class AddTask
{
    public function __construct(private readonly TaskNotifier $notifier, private readonly ApprovesOnAdd $approves) {}

    public function handle(Contact $by, Project $project, string $name, ?string $scope): Task
    {
        if ($by->withdrawn_at !== null || Gate::forUser($by)->denies('add-task')) {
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

        $approve = $this->approves->check($by, $project->group, BendDate::today());

        $task = DB::transaction(function () use ($by, $project, $name, $scope, $approve) {
            $task = new Task;
            $task->project_id = $project->id;
            $task->name = $name;
            $task->scope = $scope;
            $task->status = TaskStatus::Listed;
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
