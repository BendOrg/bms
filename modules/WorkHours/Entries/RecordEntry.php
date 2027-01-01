<?php

namespace Modules\WorkHours\Entries;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Values\Hours;
use Modules\Groups\Api\Groups;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Tasks\AddTask;
use Modules\WorkHours\Tasks\TaskStatus;

/**
 * Saves one line of hours worked. Everything is checked before anything is saved,
 * so a refused entry leaves no new task behind.
 */
class RecordEntry
{
    public function __construct(
        private readonly RecordingWindow $window,
        private readonly PolicySettings $settings,
        private readonly AddTask $addTask,
        private readonly DoubleCheck $doubles,
        private readonly CarryOver $carryOver,
        private readonly BilledPeriods $billed,
        private readonly PeriodCalendar $calendar,
        private readonly Groups $groups,
        private readonly RegisterReader $register,
    ) {}

    /**
     * @param  array<string, mixed>  $input  task_id, or project_id with new_task_name;
     *                                       work_date, hours, note, credit_contact_id, worker_contact_id,
     *                                       not_a_double (ticked when the person says the warnings are not doubles),
     *                                       count_in_period (start date of the previous or next period, when carry-over allows),
     *                                       paper_sheet_id (a line from a handed-in sheet: the sheet's person did the work,
     *                                       and the dates open on the day it was handed in apply)
     */
    public function handle(Contact $by, array $input): Entry
    {
        $sheet = $this->paperSheet($by, $input['paper_sheet_id'] ?? null);
        // The form rules (date, hours, note, a new task's name) are stated once, in EntryRules (#207).
        $input = EntryRules::check($input);
        $date = $this->workDate((string) $input['work_date'], $sheet);
        $worker = $sheet !== null ? $this->sheetPerson($sheet) : $this->worker($by, $input['worker_contact_id'] ?? null, $date);
        $credit = $this->credit($by, $worker, $input['credit_contact_id'] ?? null, $date);
        $hours = $this->hours((float) $input['hours'], $date);
        $note = is_string($input['note'] ?? null) && $input['note'] !== '' ? $input['note'] : null;
        $countIn = $this->countInPeriod($credit, $date, $input['count_in_period'] ?? null, $sheet);

        if (EntryRules::wantsNewTask($input)) {
            $task = null;
            $newTask = $this->newTask($input);
        } else {
            $task = $this->task($input['task_id']);
            $newTask = null;
        }

        $tick = $input['not_a_double'] ?? null;

        return DB::transaction(function () use ($by, $worker, $credit, $date, $hours, $note, $task, $newTask, $countIn, $sheet, $tick) {
            // Read the sheet again under a lock, so it cannot be withdrawn or checked while the line goes in.
            if ($sheet !== null) {
                $locked = PaperSheet::query()->lockForUpdate()->find($sheet->id);
                if ($locked === null || $locked->withdrawn_at !== null || $locked->status !== 'to_enter') {
                    throw ValidationException::withMessages(['paper_sheet_id' => 'This sheet is withdrawn or checked, so it takes no new lines.']);
                }
            }
            // Lock the worker's row before the doubles check and the day's maximum, so a second submit
            // for the same worker waits here and then sees this line (#203).
            Contact::query()->whereKey($worker->id)->lockForUpdate()->first(['id']);
            if ($task?->is_board) {
                $this->onOwnJob($task, $worker, $by, $sheet);
            }
            $confirmed = $this->checkDoubles($worker, $credit, $date, $task, $hours, $tick);
            // A billed period's figures stay as invoiced (#202).
            $this->billed->refuseOn($countIn ?? $date, $countIn !== null ? 'count_in_period' : 'work_date', 'Hours counted there');
            // Whoever works for a group is in it: they become a member from the day of the work (#460). A job from
            // the board is a favour to a group, so its hours join nothing.
            $groupId = (int) ($task !== null ? $task->project : $newTask[0])->getAttribute('group_id');
            $joined = ! $task?->is_board && $this->groups->includeDay($worker, $groupId, $by, $date, self::takesPart($this->register, $worker));
            if ($task === null) {
                [$project, $name] = $newTask;
                $task = $this->addTask->handle($by, $project, $name);
            }

            $entry = new Entry;
            $entry->worker_contact_id = $worker->id;
            $entry->credit_contact_id = $credit->id;
            $entry->task_id = $task->id;
            $entry->work_date = $date->toDateString();
            $entry->hours = $hours;
            $entry->count_in_period = $countIn?->toDateString();
            $entry->note = $note;
            $entry->entered_by = $by->id;
            $entry->paper_sheet_id = $sheet?->id;
            $entry->double_confirmed_by = $confirmed ? $by->id : null;
            $entry->save();
            $entry->joinedGroup = $joined ? $this->groups->find($groupId) : null;

            return $entry;
        });
    }

    /**
     * Whom a person's hours on the day may count for: someone they lived with or care for, who lived at Bend or
     * owned a lot there on that day (#417). Hours only count towards what someone owes.
     *
     * @return Collection<int, Contact>
     */
    public static function countsFor(Contact $person, CarbonImmutable $on): Collection
    {
        $register = app(RegisterReader::class);
        $housemates = $register->housemateIds($person->id, $on);
        // Any current carer may record hours that count for the person they look after.
        $caredFor = $person->caredFor()->modelKeys();

        return self::owingOn($register, $on)
            ->where('id', '!=', $person->id)
            ->where(fn ($q) => $q->whereIn('id', $housemates)->orWhereIn('id', $caredFor))
            ->orderBy('first_name')->orderBy('last_name')
            ->get();
    }

    /**
     * The people whom hours on the day may count for: everyone who lived at Bend or owned a lot there on that day
     * (#417). An owner who lives elsewhere still owes hours for a vacant lot, so they stay on the list.
     *
     * @return Builder<Contact>
     */
    public static function owingOn(RegisterReader $register, CarbonImmutable $on, ?CarbonImmutable $to = null): Builder
    {
        $owners = array_map(fn ($owning) => $owning->contactId, $register->ownershipsBetween($on, $to ?? $on));

        return Contact::offerable()->people()->whereIn('id', array_unique([...$register->residentIds($on, $to), ...$owners]));
    }

    /**
     * The people $by may count $worker's hours on the day for, as credit() checks them: anyone owing hours that
     * day for someone who records for others, otherwise the worker's household and those they care for (#417).
     *
     * @return Collection<int, Contact>
     */
    public static function creditChoices(RegisterReader $register, Contact $by, Contact $worker, CarbonImmutable $on): Collection
    {
        return Gate::forUser($by)->allows('record-for-others')
            ? self::owingOn($register, $on)->orderBy('first_name')->orderBy('last_name')->get()
            : self::countsFor($worker, $on);
    }

    /** Whether the person lives at Bend or owns a lot there today, so a membership they start goes on. */
    public static function takesPart(RegisterReader $register, Contact $person): bool
    {
        return self::owingOn($register, CarbonImmutable::now()->startOfDay())->whereKey($person->id)->exists();
    }

    private function worker(Contact $by, mixed $workerId, CarbonImmutable $on): Contact
    {
        if ($workerId !== null && $workerId !== '') {
            if (! Gate::forUser($by)->allows('record-for-others')) {
                throw new AuthorizationException('You may not record hours for someone else.');
            }
            $worker = Contact::offerable()->find((int) $workerId);
            if ($worker === null) {
                throw ValidationException::withMessages(['worker_contact_id' => 'Pick the person who did the work.']);
            }
            if ($worker->isOrganisation()) {
                throw ValidationException::withMessages(['worker_contact_id' => 'An organisation cannot work hours. Pick the person who did the work.']);
            }
            // Picked for work on a day, they lived at Bend or owned a lot there that day (#417).
            if (! self::owingOn($this->register, $on)->whereKey($worker->id)->exists()) {
                throw ValidationException::withMessages(['worker_contact_id' => 'Pick someone who lived at Bend or owned a lot there on that day.']);
            }

            return $worker;
        }

        if ($by->withdrawn_at !== null) {
            throw new AuthorizationException('Only people on the register can record hours.');
        }
        if (Gate::forUser($by)->denies('record-own-hours')) {
            throw new AuthorizationException('You can read hours but not record them.');
        }

        return $by;
    }

    private function credit(Contact $by, Contact $worker, mixed $creditId, CarbonImmutable $on): Contact
    {
        if ($creditId === null || $creditId === '' || (int) $creditId === $worker->id) {
            return $worker;
        }

        $forOthers = Gate::forUser($by)->allows('record-for-others');
        $credit = $forOthers
            ? Contact::offerable()->find((int) $creditId)
            : self::countsFor($worker, $on)->firstWhere('id', (int) $creditId);

        if ($credit?->isOrganisation()) {
            throw ValidationException::withMessages(['credit_contact_id' => 'Hours cannot count for an organisation. Pick a person.']);
        }
        if ($credit === null || ($forOthers && ! self::owingOn($this->register, $on)->whereKey($credit->id)->exists())) {
            throw ValidationException::withMessages(['credit_contact_id' => $forOthers
                ? 'These hours can count only for someone who lived at Bend or owned a lot there on that day.'
                : 'These hours can count only for someone in your household or someone you care for, who lived at Bend on that day.']);
        }

        return $credit;
    }

    /** The handed-in sheet the line comes from, or null for a line recorded online. */
    private function paperSheet(Contact $by, mixed $sheetId): ?PaperSheet
    {
        if ($sheetId === null || $sheetId === '') {
            return null;
        }
        if (! Gate::forUser($by)->allows('manage-paper-sheets')) {
            throw new AuthorizationException('You may not enter paper sheets.');
        }

        $sheet = is_numeric($sheetId) ? PaperSheet::query()->whereNull('withdrawn_at')->find((int) $sheetId) : null;
        if ($sheet === null) {
            throw ValidationException::withMessages(['paper_sheet_id' => 'Pick the paper sheet the line is on.']);
        }
        if ($sheet->status !== 'to_enter') {
            throw ValidationException::withMessages(['paper_sheet_id' => 'This sheet is checked, so it takes no new lines.']);
        }

        return $sheet;
    }

    private function sheetPerson(PaperSheet $sheet): Contact
    {
        $person = $sheet->contact_id === null ? null : Contact::current()->people()->find($sheet->contact_id);
        if ($person === null) {
            throw ValidationException::withMessages(['paper_sheet_id' => 'The person this sheet belongs to is not on the register.']);
        }

        return $person;
    }

    /**
     * The date worked. Online, the dates open today apply; on a paper sheet, the dates
     * that were open on the day it was handed in, and no later than that day.
     */
    private function workDate(string $raw, ?PaperSheet $sheet): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $raw);
        if (! $date instanceof CarbonImmutable) {
            throw ValidationException::withMessages(['work_date' => 'Give the date the work was done.']);
        }

        $today = CarbonImmutable::now()->startOfDay();
        if ($date > $today) {
            throw ValidationException::withMessages(['work_date' => 'Hours can be recorded only for today or earlier.']);
        }
        try {
            $this->calendar->containing($date);
        } catch (NoPeriodBefore $e) {
            throw ValidationException::withMessages(['work_date' => $e->getMessage()]);
        }
        if ($sheet !== null) {
            $received = CarbonImmutable::parse($sheet->received_date->toDateString());
            if (! $this->window->allows($date, $received)) {
                throw ValidationException::withMessages(['work_date' => 'Lines on this sheet can be dated from '.Format::dateLong($this->window->earliest($received)).' to '.Format::dateLong($received).', the day it was handed in.']);
            }
        } elseif (! $this->window->allows($date, $today)) {
            throw ValidationException::withMessages(['work_date' => 'Hours can be recorded from '.Format::dateLong($this->window->earliest($today)).' onwards.']);
        }

        return $date;
    }

    private function hours(float $hours, CarbonImmutable $date): float
    {
        $period = $this->calendar->containing($date);
        $max = WorkHoursRules::forPeriod($period, $this->settings)->maxHoursPerDay;
        if (Hours::fromFloat($hours)->greaterThan($max)) {
            throw ValidationException::withMessages(['hours' => 'At most '.Format::hours($max).' hours can be recorded for one day.']);
        }

        return $hours;
    }

    /**
     * Refuses a line that looks like a double unless the person ticked "These are not doubles",
     * and a day above the maximum whatever was ticked. A new task cannot have a double yet,
     * but the day total still counts. Returns whether the tick was needed and given.
     */
    private function checkDoubles(Contact $worker, Contact $credit, CarbonImmutable $date, ?Task $task, float $hours, mixed $tick): bool
    {
        $overTheDay = $this->doubles->overTheDay($worker->id, $date, $hours);
        $reasons = $task !== null
            ? $this->doubles->reasons($worker->id, $credit->id, $date, $task->id, $hours)
            : ($overTheDay !== null ? [$overTheDay] : []);
        if ($reasons === []) {
            return false;
        }

        if ($overTheDay !== null) {
            throw ValidationException::withMessages(['hours' => $overTheDay, 'doubles' => $reasons]);
        }
        if (! filter_var($tick, FILTER_VALIDATE_BOOLEAN)) {
            throw ValidationException::withMessages(['doubles' => $reasons]);
        }

        return true;
    }

    /**
     * The start of the period the hours are carried to, or null when they count in the period
     * they were worked in (left blank, or that period chosen). Anything else must be the
     * previous or next period and be allowed for the person the hours count for.
     */
    private function countInPeriod(Contact $credit, CarbonImmutable $date, mixed $raw, ?PaperSheet $sheet): ?CarbonImmutable
    {
        $raw = is_string($raw) ? trim($raw) : '';
        if ($raw === '') {
            return null;
        }

        $worked = $this->calendar->containing($date);
        if ($raw === $worked->key()) {
            return null;
        }

        foreach ($this->carryOver->choices($worked) as $choice) {
            if ($choice->key() === $raw) {
                if (! $this->carryOver->allowed($credit->id, $worked)) {
                    throw ValidationException::withMessages(['count_in_period' => 'These hours cannot be counted in another period for this person.']);
                }
                // A period closed for recording takes no carried hours either: the day of recording
                // (on a paper sheet, the day it was handed in) must still be within its cut-off (#200).
                $recordedOn = $sheet !== null ? CarbonImmutable::parse($sheet->received_date->toDateString()) : CarbonImmutable::now();
                if ($choice->start < $this->window->earliest($recordedOn)) {
                    throw ValidationException::withMessages(['count_in_period' => 'The period '.$choice->label().' is closed for recording, so hours can no longer be counted in it.']);
                }

                return $choice->start;
            }
        }

        throw ValidationException::withMessages(['count_in_period' => 'Hours can be counted only in the period before, the period they were worked in or the period after.']);
    }

    private function task(mixed $taskId): Task
    {
        $task = is_numeric($taskId) ? Task::query()->with('project.group')->find((int) $taskId) : null;

        $problem = match (true) {
            $task === null => 'Pick a task from the list.',
            $task->withdrawn_at !== null => 'This task is withdrawn, so it takes no hours.',
            $task->status === TaskStatus::Declined => 'This task was declined, so it takes no hours.',
            $task->is_board && $task->status === TaskStatus::Closed => 'This job is completed, so it takes no new hours. Reopen it on the job board first.',
            $task->status === TaskStatus::Closed => 'This task is closed, so it takes no new hours.',
            ! $task->counts() => 'This task takes no hours.',
            $task->project->completed_at !== null || $task->project->withdrawn_at !== null || $task->project->group->withdrawn_at !== null => 'This task\'s project is finished, so it takes no new hours.',
            default => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages(['task_id' => $problem]);
        }

        return $task;
    }

    /**
     * A job from the board takes the hours of the person who took it, until it is completed or given back (#476). Read under
     * a lock, so it cannot change hands while the hours go in. A paper sheet lists tasks only.
     */
    private function onOwnJob(Task $task, Contact $worker, Contact $by, ?PaperSheet $sheet): void
    {
        $job = BoardJob::query()->where('task_id', $task->id)->lockForUpdate()->first();
        $taker = $job?->state === JobState::Taken ? (int) $job->taken_by_contact_id : null;
        if ($sheet === null && $taker === $worker->id) {
            return;
        }

        throw ValidationException::withMessages(match (true) {
            $sheet !== null => ['task_id' => 'This is a job from the job board. Whoever took it records its hours on Record time.'],
            $taker === $by->id => ['worker_contact_id' => 'You took this job, so only your own hours go on it.'],
            default => ['task_id' => 'Only the person who took this job records hours on it. Take it on the job board first.'],
        });
    }

    /**
     * The project a new task goes under, with the task's name (already checked by EntryRules).
     *
     * @param  array<string, mixed>  $input
     * @return array{0: Project, 1: string}
     */
    private function newTask(array $input): array
    {
        $projectId = $input['project_id'] ?? null;
        $project = is_numeric($projectId) ? Project::query()->with('group')->find((int) $projectId) : null;
        if ($project === null || $project->completed_at !== null || $project->withdrawn_at !== null || $project->group->withdrawn_at !== null) {
            throw ValidationException::withMessages(['task_id' => 'Pick a task from the list, or a group\'s project for something not on the list.']);
        }

        return [$project, (string) $input['new_task_name']];
    }
}
