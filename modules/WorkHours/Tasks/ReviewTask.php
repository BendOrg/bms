<?php

namespace Modules\WorkHours\Tasks;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;

/**
 * A convenor's steps on a task: approve, decline with a note, close or reopen; and putting a declined task back. Each is an
 * audited change of state on the task (the rule 10 ruling).
 */
class ReviewTask
{
    public function __construct(
        private readonly TaskNotifier $notifier,
        private readonly RecordingWindow $window,
        private readonly BilledPeriods $billed,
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

        if (Gate::forUser($by)->denies('review-tasks')) {
            // Declining drops every entry on the task, so a convenor may do it only while every one can still be recorded again (#199).
            $earliest = $task->entries()->whereNull('withdrawn_at')->min('work_date');
            if ($earliest !== null && CarbonImmutable::parse($earliest)->startOfDay() < $this->window->earliest(BendDate::today())) {
                throw ValidationException::withMessages(['task' => 'Hours on this task can no longer be recorded, so only someone who reviews tasks can decline it now.']);
            }
        }

        // Declining drops every entry on the task, so not while any counts in a billed period (#202).
        $bill = $this->billed->billedForTask($task);
        if ($bill !== null) {
            $this->billed->refuse($bill, 'task', 'Declining this task');
        }

        $task->status = TaskStatus::Declined;
        $task->declined_by = $by->id;
        $task->declined_at = now();
        $task->note = $note;
        $task->save();

        $this->notifier->declined($task);
    }

    /**
     * Puts a declined task back on the list, so its entries count again (#199). Only someone who
     * reviews tasks may, and not while any of its entries counts in a billed period.
     */
    public function reinstate(Contact $by, Task $task): void
    {
        if (Gate::forUser($by)->denies('review-tasks')) {
            throw new AuthorizationException('Only someone who reviews tasks can put a declined task back.');
        }
        if ($task->status !== TaskStatus::Declined || $task->withdrawn_at !== null) {
            throw ValidationException::withMessages(['task' => 'Only a declined task can be put back on the list.']);
        }
        $bill = $this->billed->billedForTask($task);
        if ($bill !== null) {
            $this->billed->refuse($bill, 'task', 'Putting this task back');
        }

        $task->status = TaskStatus::Listed;
        $task->declined_by = null;
        $task->declined_at = null;
        $task->note = null;
        $task->save();
    }

    public function close(Contact $by, Task $task): void
    {
        $this->mayManage($by, $task);
        $this->listed($task);

        $task->status = TaskStatus::Closed;
        $task->closed_by = $by->id;
        $task->closed_at = now();
        $task->save();
    }

    /**
     * Puts a closed task back on the list (#452), so hours can be recorded on it again. Its hours counted all along,
     * so no bill stands in the way.
     */
    public function reopen(Contact $by, Task $task): void
    {
        $this->mayManage($by, $task);
        if ($task->status !== TaskStatus::Closed || $task->getAttribute('withdrawn_at') !== null) {
            throw ValidationException::withMessages(['task' => 'Only a closed task can be reopened.']);
        }
        if ($task->project->completed_at !== null || $task->project->withdrawn_at !== null) {
            throw ValidationException::withMessages(['task' => 'The task\'s project is completed. Reopen the project first.']);
        }
        if ($task->project->group->withdrawn_at !== null) {
            throw ValidationException::withMessages(['task' => 'The task\'s group is withdrawn, so it takes no open tasks.']);
        }

        $task->status = TaskStatus::Listed;
        $task->closed_by = null;
        $task->closed_at = null;
        $task->save();
    }

    private function mayManage(Contact $by, Task $task): void
    {
        $task->loadMissing('project.group');
        if (Gate::forUser($by)->denies('manage-group-tasks', $task->project->group)) {
            throw new AuthorizationException('You may not manage this group\'s tasks.');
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
        if ($task->status !== TaskStatus::Listed || $task->withdrawn_at !== null) {
            throw ValidationException::withMessages(['task' => 'This task is already '.($task->withdrawn_at !== null ? 'withdrawn' : $task->status->value).'.']);
        }
    }
}
