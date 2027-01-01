<?php

namespace Modules\WorkHours\Board;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Entries\RecordLines;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;
use Throwable;

/**
 * The job board. Anyone posts a job for a group, and a neighbour takes it, records hours on it as they go and marks it
 * completed (#476). They can give it back midway, hours and all, for somebody else to take.
 * Every step is an audited change of state on the job (the rule 10 ruling).
 */
class BoardJobs
{
    /** The project a group's jobs go under when no project is picked; made when first needed. */
    public const GENERAL = 'General jobs';

    public function __construct(
        private readonly RecordLines $lines,
        private readonly Groups $groups,
    ) {}

    public function post(Contact $by, Group $g, ?Project $p, string $what, ?string $details, ?float $estHours, ?string $neededBy): BoardJob
    {
        $this->person($by, 'Only people on the register can post a job.');

        $what = trim($what);
        $details = $details === null || trim($details) === '' ? null : trim($details);
        // The form's rules, stated once (#207).
        JobPostingRules::check(['what' => $what, 'details' => $details, 'est_hours' => $estHours, 'needed_by' => $neededBy === null || trim($neededBy) === '' ? null : $neededBy]);
        $needed = $neededBy === null || trim($neededBy) === '' ? null : CarbonImmutable::createFromFormat('!Y-m-d', $neededBy);

        if ($g->withdrawn_at !== null) {
            throw ValidationException::withMessages(['where' => 'This group is withdrawn, so it takes no jobs.']);
        }
        if ($g->isCommittee()) {
            throw ValidationException::withMessages(['where' => 'Post the job to one of the committee\'s teams.']);
        }
        if ($p !== null && ($p->group_id !== $g->id || $p->completed_at !== null || $p->withdrawn_at !== null)) {
            throw ValidationException::withMessages(['where' => 'Pick one of the group\'s open projects.']);
        }

        return DB::transaction(function () use ($by, $g, $p, $what, $details, $estHours, $needed) {
            $task = new Task;
            $task->project_id = ($p ?? $this->generalJobs($g))->id;
            $task->name = $what;
            $task->status = TaskStatus::Listed;
            $task->is_board = true;
            $task->added_by = $by->id;
            $task->save();

            $job = new BoardJob;
            $job->task_id = $task->id;
            $job->state = JobState::Open;
            $job->details = $details;
            $job->est_hours = $estHours;
            $job->needed_by = $needed?->toDateString();
            $job->posted_by = $by->id;
            $job->save();

            return $job;
        });
    }

    public function take(Contact $by, BoardJob $job): void
    {
        $person = $this->person($by, 'Only people on the register can take a job.');

        DB::transaction(function () use ($job, $person) {
            $locked = $this->locked($job);
            $this->live($locked);
            $this->inState($locked, JobState::Open, 'This job is no longer open.');

            $locked->state = JobState::Taken;
            $locked->taken_by_contact_id = $person->id;
            $locked->taken_at = now();
            $this->clearCheck($locked);
            $locked->save();
        });
    }

    public function giveBack(Contact $by, BoardJob $job): void
    {
        $this->taker($by, $job, 'Only the person who took the job can give it back.');

        DB::transaction(function () use ($by, $job) {
            $locked = $this->locked($job);
            $this->taker($by, $locked, 'Only the person who took the job can give it back.');
            $this->inState($locked, JobState::Taken, 'Only a job that is taken and not yet completed can be given back.');

            $locked->state = JobState::Open;
            $locked->taken_by_contact_id = null;
            $locked->taken_at = null;
            $this->clearCheck($locked);
            $locked->save();
        });
    }

    /**
     * Records hours on the job from Record time and completes it with them, all or nothing.
     *
     * @param  array<int|string, array<string, mixed>>  $lines  as RecordLines takes them
     * @return array{0: list<Entry>, 1: BoardJob}
     */
    public function recordAndComplete(Contact $by, BoardJob $job, array $lines, ?UploadedFile $photo): array
    {
        return $this->withPhoto($photo, fn (?string $path): array => DB::transaction(fn (): array => [
            $this->lines->handle($by, ['task_id' => $job->task_id], $lines),
            $this->finish($by, $job, $path),
        ], 3));
    }

    /** Completes a job whose hours are recorded already, or that took none. */
    public function complete(Contact $by, BoardJob $job, ?UploadedFile $photo): BoardJob
    {
        return $this->withPhoto($photo, fn (?string $path): BoardJob => DB::transaction(fn (): BoardJob => $this->finish($by, $job, $path), 3));
    }

    /**
     * The job is done on the last day with hours on it, or today when it has none, and its task closes: nobody
     * checks it (#462, #476).
     */
    private function finish(Contact $by, BoardJob $job, ?string $photoPath): BoardJob
    {
        $locked = $this->locked($job);
        $this->taker($by, $locked, 'Only the person who took the job can complete it.');
        $this->live($locked);
        $this->inState($locked, JobState::Taken, 'Only a job you have taken can be completed.');

        $last = Entry::query()->where('task_id', $locked->task_id)->whereNull('withdrawn_at')->max('work_date');
        $locked->state = JobState::Done;
        $locked->setAttribute('finished_on', is_string($last) ? substr($last, 0, 10) : BendDate::today()->toDateString());
        $locked->claim_photo_path = $photoPath;
        $locked->save();

        $task = $locked->task;
        $task->status = TaskStatus::Closed;
        $task->closed_by = $by->id;
        $task->closed_at = now();
        $task->save();

        return $locked;
    }

    /**
     * Puts a completed job back in the hands of whoever did it, or on the board when they are no longer on the register.
     * Its hours stay; its photo showed the finished work, so it goes (#476).
     */
    public function reopen(Contact $by, BoardJob $job): BoardJob
    {
        [$reopened, $photo] = DB::transaction(function () use ($by, $job): array {
            $locked = $this->locked($job);
            if (Gate::forUser($by)->denies('reopen-wh-job', $locked)) {
                throw new AuthorizationException('Only the person who did the job, the group\'s convenor or an officer reopens it.');
            }
            $task = $locked->task;
            if (! $locked->isDone() || $locked->getAttribute('withdrawn_at') !== null || $task->getAttribute('withdrawn_at') !== null) {
                throw ValidationException::withMessages(['job' => 'Only a completed job can be reopened.']);
            }
            if ($task->project->completed_at !== null || $task->project->withdrawn_at !== null) {
                throw ValidationException::withMessages(['job' => 'The job\'s project is completed. Reopen the project first.']);
            }
            if ($task->project->group->withdrawn_at !== null) {
                throw ValidationException::withMessages(['job' => 'The job\'s group is withdrawn, so it takes no open jobs.']);
            }

            $photo = $locked->claim_photo_path;
            $here = $locked->taker !== null && $locked->taker->withdrawn_at === null;
            $locked->state = $here ? JobState::Taken : JobState::Open;
            if (! $here) {
                $locked->taken_by_contact_id = null;
                $locked->taken_at = null;
            }
            $locked->finished_on = null;
            $locked->claimed_at = null;
            $locked->claim_entry_id = null;
            $locked->claim_photo_path = null;
            $locked->save();

            $task->status = TaskStatus::Listed;
            $task->closed_by = null;
            $task->closed_at = null;
            $task->save();

            return [$locked, $photo];
        }, 3);

        if ($photo !== null) {
            Storage::disk('local')->delete($photo);
        }

        return $reopened;
    }

    /**
     * Keeps the photo, if any, on the private disk under a random name, before the work's transaction; it goes again
     * when the work is refused.
     *
     * @template T
     *
     * @param  Closure(?string): T  $work
     * @return T
     */
    private function withPhoto(?UploadedFile $photo, Closure $work): mixed
    {
        $path = $photo?->store('workhours/board-photos', 'local') ?: null;
        try {
            return $work($path);
        } catch (Throwable $e) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    /**
     * Withdraws a job that is open or taken, with its board task, so it leaves the board and takes no hours.
     * The poster or the group's managers may; a completed one is reopened first.
     */
    public function withdraw(Contact $by, BoardJob $job, string $reason): void
    {
        if (Gate::forUser($by)->denies('withdraw-board-job', $job)) {
            throw new AuthorizationException('Only the person who posted the job and those who manage the group\'s tasks can withdraw it.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the job is withdrawn.']);
        }
        if (mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Keep the reason to 255 characters.']);
        }

        DB::transaction(function () use ($job, $reason) {
            $locked = $this->locked($job);
            $state = in_array($locked->state, [JobState::Open, JobState::Taken], true) ? $locked->state : JobState::Open;
            $this->inState($locked, $state, 'Only an open or taken job can be withdrawn. Reopen a completed one first.');

            // The state is saved first: withdraw() refuses a model with unsaved changes.
            $locked->state = JobState::Withdrawn;
            $locked->save();
            $locked->withdraw($reason);

            $task = $locked->task;
            if ($task->getAttribute('withdrawn_at') === null) {
                $task->withdraw($reason);
            }
        });
    }

    /** A new taker starts clean: the note on a claim taken back, from before #476, was for someone else. */
    private function clearCheck(BoardJob $job): void
    {
        $job->checked_by = null;
        $job->checked_at = null;
        $job->check_note = null;
    }

    /**
     * The group's open "General jobs" project, made on first use. Called inside the posting's
     * transaction; the group row is locked first, so two first postings cannot each make one (#210).
     */
    private function generalJobs(Group $g): Project
    {
        $this->groups->lock($g);

        $project = Project::query()
            ->where('group_id', $g->id)
            ->where('name', self::GENERAL)
            ->whereNull('completed_at')
            ->whereNull('withdrawn_at')
            ->lockForUpdate()
            ->first();
        if ($project !== null) {
            return $project;
        }

        $project = new Project;
        $project->group_id = $g->id;
        $project->name = self::GENERAL;
        $project->save();

        return $project;
    }

    private function person(Contact $by, string $refusal): Contact
    {
        if ($by->withdrawn_at !== null || Gate::forUser($by)->denies('use-board')) {
            throw new AuthorizationException($refusal);
        }

        return $by;
    }

    private function taker(Contact $by, BoardJob $job, string $refusal): void
    {
        $person = $this->person($by, $refusal);
        if ($job->taken_by_contact_id === null || (int) $job->taken_by_contact_id !== $person->id) {
            throw new AuthorizationException($refusal);
        }
    }

    /** The job read again and locked, so two people cannot take it at once. */
    private function locked(BoardJob $job): BoardJob
    {
        return BoardJob::query()->with('task')->lockForUpdate()->findOrFail($job->id);
    }

    /**
     * Refuses a job that can no longer be taken or completed (see BoardJob::scopeLive). Giving a job back
     * stays possible, so a job under a finished project or group can be settled.
     */
    private function live(BoardJob $job): void
    {
        if (! BoardJob::query()->live()->whereKey($job->id)->exists()) {
            throw ValidationException::withMessages(['job' => 'This job is withdrawn or no longer listed.']);
        }
    }

    private function inState(BoardJob $job, JobState $state, string $problem): void
    {
        $task = $job->relationLoaded('task') ? $job->task : $job->task()->first();
        $usable = $job->withdrawn_at === null && $task !== null && $task->getAttribute('withdrawn_at') === null && ($job->isDone() || $task->status === TaskStatus::Listed);
        if (! $usable || $job->state !== $state) {
            throw ValidationException::withMessages(['job' => $usable ? $problem : 'This job is withdrawn or no longer listed.']);
        }
    }
}
