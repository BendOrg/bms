<?php

namespace Modules\WorkHours\Tasks;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\Task;

/**
 * A convenor's steps on a task: approve, decline with a note, or close. Each is an
 * audited change of state on the task (the rule 10 ruling).
 */
class ReviewTask
{
    public function __construct(
        private readonly TaskNotifier $notifier,
        private readonly RecordingWindow $window,
    ) {}

    public function approve(Contact $by, Task $task): void
    {
        $this->mayManage($by, $task);
        $this->notOwn($by, $task, 'approve');
        $this->listed($task);

        if ($task->approved_at !== null) {
            return;
        }

        $task->approved_by = $by->id;
        $task->approved_at = now();
        $task->save();
    }

    public function decline(Contact $by, Task $task, string $note): void
    {
        $this->mayManage($by, $task);
        $this->notOwn($by, $task, 'decline');

        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'Give a note saying why the task is declined.']);
        }
        if (mb_strlen($note) > 255) {
            throw ValidationException::withMessages(['note' => 'Keep the note to 255 characters.']);
        }
        $this->listed($task);

        if (! $this->is($by, AccessLevel::Treasurer, AccessLevel::Secretary)) {
            $latest = $task->entries()->whereNull('withdrawn_at')->max('work_date');
            if ($latest !== null && CarbonImmutable::parse($latest)->startOfDay() < $this->window->earliest(CarbonImmutable::today())) {
                throw ValidationException::withMessages(['task' => 'Hours on this task can no longer be recorded, so only the Treasurer or the Secretary can decline it now.']);
            }
        }

        $task->status = 'declined';
        $task->declined_by = $by->id;
        $task->declined_at = now();
        $task->note = $note;
        $task->save();

        $this->notifier->declined($task);
    }

    public function close(Contact $by, Task $task): void
    {
        $this->mayManage($by, $task);
        $this->listed($task);

        $task->status = 'closed';
        $task->closed_by = $by->id;
        $task->closed_at = now();
        $task->save();
    }

    private function mayManage(Contact $by, Task $task): void
    {
        $task->loadMissing('project.group');
        if (Gate::forUser($by)->denies('manage-group-tasks', $task->project->group)) {
            throw new AuthorizationException('Only the group\'s convenors, the Treasurer and the Secretary can do this.');
        }
        // A board job is checked on the job board (done or not finished), never approved, declined or closed here.
        if ($task->is_board) {
            throw ValidationException::withMessages(['task' => 'This is a job-board job; check it on the job board.']);
        }
    }

    private function notOwn(Contact $by, Task $task, string $step): void
    {
        if ($task->added_by === $by->id) {
            throw new AuthorizationException("You added this task, so someone else has to {$step} it.");
        }
    }

    private function listed(Task $task): void
    {
        if ($task->status !== 'listed' || $task->withdrawn_at !== null) {
            throw ValidationException::withMessages(['task' => 'This task is already '.($task->withdrawn_at !== null ? 'withdrawn' : $task->status).'.']);
        }
    }

    private function is(Contact $user, AccessLevel ...$levels): bool
    {
        return in_array($user->access_level, $levels, true);
    }
}
