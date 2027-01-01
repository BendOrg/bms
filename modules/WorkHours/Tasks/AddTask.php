<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;

/**
 * Lists a new task at once. Nobody approves it (#462).
 */
class AddTask
{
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

        return DB::transaction(function () use ($by, $project, $name, $scope) {
            $task = new Task;
            $task->project_id = $project->id;
            $task->name = $name;
            $task->scope = $scope;
            $task->status = TaskStatus::Listed;
            $task->is_board = false;
            $task->added_by = $by->id;
            $task->save();

            return $task;
        });
    }
}
