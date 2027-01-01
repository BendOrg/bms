<?php

namespace Modules\WorkHours\Board;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Tasks\TaskStatus;
use Throwable;

/**
 * The job board. Anyone posts a job for a group, a neighbour takes it and claims the hours
 * when it is done: they count at once and the job is done (#462). A wrong claim is taken back.
 * Every step is an audited change of state on the job (the rule 10 ruling).
 */
class BoardJobs
{
    /** The project a group's jobs go under when no project is picked; made when first needed. */
    public const GENERAL = 'General jobs';

    public function __construct(
        private readonly RecordEntry $record,
        private readonly PolicySettings $settings,
        private readonly BilledPeriods $billed,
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
            $this->inState($locked, JobState::Taken, 'Only a job that is taken and not yet claimed can be given back.');

            $locked->state = JobState::Open;
            $locked->taken_by_contact_id = null;
            $locked->taken_at = null;
            $this->clearCheck($locked);
            $locked->save();
        });
    }

    /**
     * Records the claim as an entry on the job's task, through the same rules as the record form,
     * and the job is done: nobody checks it (#462). The photo, if any, goes to the private disk under a random name.
     */
    public function claim(Contact $by, BoardJob $job, string $finishedOn, float $hours, ?UploadedFile $photo, ?string $note): Entry
    {
        $this->taker($by, $job, 'Only the person who took the job can claim it.');
        $this->inState($job, JobState::Taken, 'Only a job you have taken can be claimed.');

        $path = $photo?->store('workhours/board-photos', 'local');

        try {
            return DB::transaction(function () use ($by, $job, $finishedOn, $hours, $note, $path) {
                $locked = $this->locked($job);
                $this->live($locked);
                $this->taker($by, $locked, 'Only the person who took the job can claim it.');
                $this->inState($locked, JobState::Taken, 'Only a job you have taken can be claimed.');

                $entry = $this->record->handle($by, [
                    'task_id' => $locked->task_id,
                    'work_date' => $finishedOn,
                    'hours' => $hours,
                    'note' => $note,
                ], allowBoard: true);

                $locked->state = JobState::Done;
                $locked->claimed_at = now();
                $locked->claim_entry_id = $entry->id;
                $locked->claim_photo_path = $path;
                $locked->save();

                return $entry;
            });
        } catch (Throwable $e) {
            if ($path !== null && $path !== false) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    /**
     * Takes a claim back: withdraws its hours with the reason and gives the job back to whoever took it, who can claim
     * it again or give it back. For the claimer while the date can be recorded, and for an officer (the withdraw-entry
     * gate says who); the board has no other check on a claim (#462).
     */
    public function takeBack(Contact $by, Entry $entry, string $reason): void
    {
        $photo = DB::transaction(function () use ($by, $entry, $reason): ?string {
            $locked = BoardJob::query()->where('claim_entry_id', $entry->id)->lockForUpdate()->first();
            $claim = Entry::query()->lockForUpdate()->findOrFail($entry->id);
            if ($claim->withdrawn_at !== null) {
                throw ValidationException::withMessages(['entry' => 'These hours were withdrawn already.']);
            }
            $bill = $this->billed->billedForEntry($claim);
            if ($bill !== null) {
                $this->billed->refuse($bill, 'entry', 'Taking back the claimed hours');
            }
            $claim->withdraw($reason);
            if ($locked === null || ! $locked->isDone()) {
                return null;
            }

            $photo = $locked->claim_photo_path;
            $locked->state = JobState::Taken;
            $locked->claimed_at = null;
            $locked->claim_entry_id = null;
            $locked->claim_photo_path = null;
            $locked->checked_by = $by->id;
            $locked->checked_at = now();
            $locked->check_note = $reason;
            $locked->save();

            return $photo;
        });

        // The photo belonged to the claim that was taken back; it must not stay behind unreachable.
        if ($photo !== null) {
            Storage::disk('local')->delete($photo);
        }
    }

    /**
     * Withdraws a job that is open or taken, with its board task, so it leaves the board and takes no hours.
     * The poster or the group's managers may; the claim of a done one is taken back first.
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
            $this->inState($locked, $state, 'Only an open or taken job can be withdrawn. Take back the hours of a finished one first.');

            // The state is saved first: withdraw() refuses a model with unsaved changes.
            $locked->state = JobState::Withdrawn;
            $locked->save();
            $locked->withdraw($reason);

            $task = $locked->task;
            if ($task->withdrawn_at === null) {
                $task->withdraw($reason);
            }
        });
    }

    /** A new taker starts clean: the note on a claim taken back was for someone else. */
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
     * Refuses a job that can no longer be taken or claimed (see BoardJob::scopeLive). Giving a job back
     * and taking a claim back stay possible, so a job under a finished project or group can be settled.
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
        $usable = $job->withdrawn_at === null && $task !== null && $task->withdrawn_at === null && $task->status === TaskStatus::Listed;
        if (! $usable || $job->state !== $state) {
            throw ValidationException::withMessages(['job' => $usable ? $problem : 'This job is withdrawn or no longer listed.']);
        }
    }
}
