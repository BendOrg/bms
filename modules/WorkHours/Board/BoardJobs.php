<?php

namespace Modules\WorkHours\Board;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Group;
use Modules\Register\Models\Person;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Mail\BoardJobClaimed;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Tasks\TaskNotifier;
use Throwable;

/**
 * The job board. Anyone posts a job for a group, a neighbour takes it and claims the hours
 * when it is done (they count at once), and the group checks it: done, or not finished yet.
 * Every step is an audited change of state on the job (the rule 10 ruling).
 */
class BoardJobs
{
    /** The project a group's jobs go under when no project is picked; made when first needed. */
    public const GENERAL = 'General jobs';

    public function __construct(
        private readonly TaskNotifier $notifier,
        private readonly RecordEntry $record,
        private readonly PolicySettings $settings,
    ) {}

    public function post(User $by, Group $g, ?Project $p, string $what, ?string $details, ?float $estHours, ?string $neededBy): BoardJob
    {
        $this->person($by, 'Only people on the register can post a job.');

        $what = trim($what);
        if ($what === '' || mb_strlen($what) > 160) {
            throw ValidationException::withMessages(['what' => 'Say what the job is, in up to 160 characters.']);
        }
        $details = $details === null || trim($details) === '' ? null : trim($details);
        if ($details !== null && mb_strlen($details) > 1000) {
            throw ValidationException::withMessages(['details' => 'Keep the details to 1000 characters.']);
        }
        if ($estHours !== null && ($estHours <= 0 || $estHours > 999.99)) {
            throw ValidationException::withMessages(['est_hours' => 'Give the estimated hours as a number more than 0, or leave it empty.']);
        }
        $needed = $this->neededBy($neededBy);

        if ($g->withdrawn_at !== null) {
            throw ValidationException::withMessages(['where' => 'This group is withdrawn, so it takes no jobs.']);
        }
        if ($p !== null && ($p->group_id !== $g->id || $p->completed_at !== null || $p->withdrawn_at !== null)) {
            throw ValidationException::withMessages(['where' => 'Pick one of the group\'s open projects.']);
        }

        $approve = Gate::forUser($by)->allows('manage-group-tasks', $g);

        $job = DB::transaction(function () use ($by, $g, $p, $what, $details, $estHours, $needed, $approve) {
            $task = new Task;
            $task->project_id = ($p ?? $this->generalJobs($g))->id;
            $task->name = $what;
            $task->status = 'listed';
            $task->is_board = true;
            $task->added_by = $by->id;
            if ($approve) {
                $task->approved_by = $by->id;
                $task->approved_at = now();
            }
            $task->save();

            $job = new BoardJob;
            $job->task_id = $task->id;
            $job->state = 'open';
            $job->details = $details;
            $job->est_hours = $estHours;
            $job->needed_by = $needed?->toDateString();
            $job->posted_by = $by->id;
            $job->save();

            return $job;
        });

        if (! $approve) {
            $this->notifier->added($job->task);
        }

        return $job;
    }

    public function take(User $by, BoardJob $job): void
    {
        $person = $this->person($by, 'Only people on the register can take a job.');

        DB::transaction(function () use ($job, $person) {
            $locked = $this->locked($job);
            $this->live($locked);
            $this->inState($locked, 'open', 'This job is no longer open.');

            $locked->state = 'taken';
            $locked->taken_by_person_id = $person->id;
            $locked->taken_at = now();
            $this->clearCheck($locked);
            $locked->save();
        });
    }

    public function giveBack(User $by, BoardJob $job): void
    {
        $this->taker($by, $job, 'Only the person who took the job can give it back.');

        DB::transaction(function () use ($by, $job) {
            $locked = $this->locked($job);
            $this->taker($by, $locked, 'Only the person who took the job can give it back.');
            $this->inState($locked, 'taken', 'Only a job that is taken and not yet claimed can be given back.');

            $locked->state = 'open';
            $locked->taken_by_person_id = null;
            $locked->taken_at = null;
            $this->clearCheck($locked);
            $locked->save();
        });
    }

    /**
     * Records the claim as an entry on the job's task, through the same rules as the record form,
     * and tells the group's convenors. The photo, if any, goes to the private disk under a random name.
     */
    public function claim(User $by, BoardJob $job, string $finishedOn, float $hours, ?UploadedFile $photo, ?string $note): Entry
    {
        $this->taker($by, $job, 'Only the person who took the job can claim it.');
        $this->inState($job, 'taken', 'Only a job you have taken can be claimed.');

        $path = $photo?->store('workhours/board-photos', 'local');

        try {
            [$locked, $entry] = DB::transaction(function () use ($by, $job, $finishedOn, $hours, $note, $path) {
                $locked = $this->locked($job);
                $this->live($locked);
                $this->taker($by, $locked, 'Only the person who took the job can claim it.');
                $this->inState($locked, 'taken', 'Only a job you have taken can be claimed.');

                $entry = $this->record->handle($by, [
                    'task_id' => $locked->task_id,
                    'work_date' => $finishedOn,
                    'hours' => $hours,
                    'note' => $note,
                ], allowBoard: true);

                $locked->state = 'claimed';
                $locked->claimed_at = now();
                $locked->claim_entry_id = $entry->id;
                $locked->claim_photo_path = $path;
                $locked->save();

                return [$locked, $entry];
            });
        } catch (Throwable $e) {
            if ($path !== null && $path !== false) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        $this->tellConvenors($by, $locked, $entry);

        return $entry;
    }

    public function markDone(User $by, BoardJob $job): void
    {
        $this->mayCheck($by, $job);

        DB::transaction(function () use ($by, $job) {
            $locked = $this->locked($job);
            $this->inState($locked, 'claimed', 'Only a claimed job can be checked.');
            $entry = $locked->claim_entry_id === null ? null : Entry::query()->find($locked->claim_entry_id);
            if ($entry === null || $entry->withdrawn_at !== null) {
                throw ValidationException::withMessages(['job' => 'The hours claimed for this job were withdrawn, so it cannot be marked done. Say it is not finished yet instead.']);
            }

            $locked->state = 'done';
            $locked->checked_by = $by->id;
            $locked->checked_at = now();
            $locked->check_note = null;
            $locked->save();

            // Checking the work is the group's look at the job, so a job nobody approved is approved now,
            // unless the checker posted it: nobody approves their own task.
            $task = $locked->task;
            if ($task->approved_at === null && (int) $task->added_by !== $by->id) {
                $task->approved_by = $by->id;
                $task->approved_at = now();
                $task->save();
            }
        });
    }

    /** Withdraws the claim's entry with the note and gives the job back to the person who took it. */
    public function notFinished(User $by, BoardJob $job, string $note): void
    {
        $this->mayCheck($by, $job);

        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'Say what is still to be done.']);
        }
        if (mb_strlen($note) > 255) {
            throw ValidationException::withMessages(['note' => 'Keep the note to 255 characters.']);
        }

        DB::transaction(function () use ($by, $job, $note) {
            $locked = $this->locked($job);
            $this->inState($locked, 'claimed', 'Only a claimed job can be checked.');

            $entry = $locked->claim_entry_id === null ? null : Entry::query()->find($locked->claim_entry_id);
            if ($entry !== null && $entry->withdrawn_at === null) {
                $entry->withdraw($note);
            }

            $locked->state = 'taken';
            $locked->claimed_at = null;
            $locked->claim_entry_id = null;
            $locked->claim_photo_path = null;
            $locked->checked_by = $by->id;
            $locked->checked_at = now();
            $locked->check_note = $note;
            $locked->save();
        });
    }

    /**
     * Withdraws a job that is open or taken, with its board task, so it leaves the board and takes no hours.
     * The poster or the group's managers may; a claimed job is checked first ("not finished" gives it back).
     */
    public function withdraw(User $by, BoardJob $job, string $reason): void
    {
        if (Gate::forUser($by)->denies('withdraw-board-job', $job)) {
            throw new AuthorizationException('Only the person who posted the job, the group\'s convenors, the Treasurer and the Secretary can withdraw it.');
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
            $state = in_array($locked->state, ['open', 'taken'], true) ? $locked->state : 'open';
            $this->inState($locked, $state, 'Only an open or taken job can be withdrawn; a claimed job is checked first.');

            // The state is saved first: withdraw() refuses a model with unsaved changes.
            $locked->state = 'withdrawn';
            $locked->save();
            $locked->withdraw($reason);

            $task = $locked->task;
            if ($task->withdrawn_at === null) {
                $task->withdraw($reason);
            }
        });
    }

    /** A new taker starts clean: the last check's note was for someone else. */
    private function clearCheck(BoardJob $job): void
    {
        $job->checked_by = null;
        $job->checked_at = null;
        $job->check_note = null;
    }

    /** Whether a claim of these hours is far enough over the job's estimate to be flagged. */
    public function flagged(BoardJob $job, Entry $entry): bool
    {
        if ($job->est_hours === null) {
            return false;
        }
        $date = CarbonImmutable::parse($entry->work_date->toDateString());
        $percent = WorkHoursRules::forPeriod((new PeriodCalendar($this->settings))->containing($date), $this->settings)->boardFlagOverPercent;

        return $entry->hours > $job->est_hours * (1 + $percent / 100);
    }

    private function tellConvenors(User $by, BoardJob $job, Entry $entry): void
    {
        $job->loadMissing('task.project.group');
        $flagged = $this->flagged($job, $entry);

        foreach ($this->notifier->recipients($job->task->project->group, $by) as $user) {
            try {
                Mail::to($user)->send(new BoardJobClaimed($job, $flagged));
            } catch (Throwable $e) {
                AuditTrail::record('workhours', 'board_mail_failed', 'Board claim mail to '.$user->email.' about job #'.$job->id.' failed ('.$e::class.').', $job);
            }
        }
    }

    private function generalJobs(Group $g): Project
    {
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

    private function neededBy(?string $raw): ?CarbonImmutable
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? CarbonImmutable::createFromFormat('!Y-m-d', $raw) : false;
        if ($date === false || $date->toDateString() !== $raw) {
            throw ValidationException::withMessages(['needed_by' => 'Give the date it is needed by, or leave it empty.']);
        }
        if ($date < CarbonImmutable::today()) {
            throw ValidationException::withMessages(['needed_by' => 'The date it is needed by cannot be in the past.']);
        }

        return $date;
    }

    private function person(User $by, string $refusal): Person
    {
        $person = $by->person;
        if ($by->access_level === AccessLevel::Auditor || $person === null || $person->withdrawn_at !== null) {
            throw new AuthorizationException($refusal);
        }

        return $person;
    }

    private function taker(User $by, BoardJob $job, string $refusal): void
    {
        $person = $this->person($by, $refusal);
        if ($job->taken_by_person_id === null || (int) $job->taken_by_person_id !== $person->id) {
            throw new AuthorizationException($refusal);
        }
    }

    private function mayCheck(User $by, BoardJob $job): void
    {
        if (Gate::forUser($by)->allows('check-board-job', $job)) {
            return;
        }
        $person = $by->person;
        if ($person !== null && $job->taken_by_person_id !== null && (int) $job->taken_by_person_id === $person->id) {
            throw new AuthorizationException('You did this job, so someone else checks it.');
        }
        throw new AuthorizationException('Only the group\'s convenors, the Treasurer and the Secretary can check this job.');
    }

    /** The job read again and locked, so two people cannot take or check it at once. */
    private function locked(BoardJob $job): BoardJob
    {
        return BoardJob::query()->with('task')->lockForUpdate()->findOrFail($job->id);
    }

    /**
     * Refuses a job that can no longer be taken or claimed (see BoardJob::scopeLive). Giving a job back
     * and checking a claimed one stay possible, so a job under a finished project or group can be settled.
     */
    private function live(BoardJob $job): void
    {
        if (! BoardJob::query()->live()->whereKey($job->id)->exists()) {
            throw ValidationException::withMessages(['job' => 'This job is withdrawn or no longer listed.']);
        }
    }

    private function inState(BoardJob $job, string $state, string $problem): void
    {
        $task = $job->relationLoaded('task') ? $job->task : $job->task()->first();
        $usable = $job->withdrawn_at === null && $task !== null && $task->withdrawn_at === null && $task->status === 'listed';
        if (! $usable || $job->state !== $state) {
            throw ValidationException::withMessages(['job' => $usable ? $problem : 'This job is withdrawn or no longer listed.']);
        }
    }
}
