<?php

namespace Modules\WorkHours\Entries;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Tasks\AddTask;
use Throwable;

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
    ) {}

    /**
     * @param  array<string, mixed>  $input  task_id, or project_id with new_task_name and new_task_scope;
     *                                       work_date, hours, note, credit_contact_id, worker_contact_id,
     *                                       not_a_double (ticked when the person says the warnings are not doubles),
     *                                       count_in_period (start date of the previous or next period, when carry-over allows),
     *                                       paper_sheet_id (a line from a handed-in sheet: the sheet's person did the work,
     *                                       and the dates open on the day it was handed in apply)
     * @param  bool  $allowBoard  accept a job-board task (the job board only; the form never does)
     */
    public function handle(Contact $by, array $input, bool $allowBoard = false): Entry
    {
        $sheet = $this->paperSheet($by, $input['paper_sheet_id'] ?? null);
        $worker = $sheet !== null ? $this->sheetPerson($sheet) : $this->worker($by, $input['worker_contact_id'] ?? null);
        $credit = $this->credit($by, $worker, $input['credit_contact_id'] ?? null);
        $date = $this->workDate($input['work_date'] ?? null, $sheet);
        $hours = $this->hours($input['hours'] ?? null, $date, $allowBoard ? $worker : null);
        $note = $this->note($input['note'] ?? null);
        $countIn = $this->countInPeriod($credit, $date, $input['count_in_period'] ?? null, $sheet);

        $taskId = $input['task_id'] ?? null;
        if ($taskId !== null && $taskId !== '') {
            $task = $this->task($taskId, $allowBoard);
            $newTask = null;
        } else {
            $task = null;
            $newTask = $this->newTask($by, $input);
        }

        $tick = $input['not_a_double'] ?? null;

        return DB::transaction(function () use ($by, $worker, $credit, $date, $hours, $note, $task, $newTask, $countIn, $sheet, $tick, $allowBoard) {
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
            $confirmed = $this->checkDoubles($worker, $credit, $date, $task, $hours, $tick, $allowBoard);
            // A billed period's figures stay as invoiced (#202).
            $this->billed->refuseOn($countIn ?? $date, $countIn !== null ? 'count_in_period' : 'work_date', 'Hours counted there');
            if ($task === null) {
                [$project, $name, $scope] = $newTask;
                $task = $this->addTask->handle($by, $project, $name, $scope);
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

            return $entry;
        });
    }

    /**
     * The people a resident may count their own hours for, other than themselves:
     * the people of their current households and the people they care for.
     *
     * @return Collection<int, Contact>
     */
    public static function countsFor(Contact $person): Collection
    {
        $today = CarbonImmutable::now()->toDateString();
        $current = fn ($query) => $query->whereNull('withdrawn_at')
            ->where('moved_in', '<=', $today)
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today));

        $households = Occupancy::query()->where('contact_id', $person->id)->where($current)->select('household_id');
        $housemates = Occupancy::query()->whereIn('household_id', $households)->where($current)->select('contact_id');
        // Any current carer may record hours that count for the person they look after.
        $caredFor = CarerLink::query()->inForce()->where('carer_contact_id', $person->id)->select('contact_id');

        return Contact::offerable()
            ->people()
            ->where('id', '!=', $person->id)
            ->where(fn ($q) => $q->whereIn('id', $housemates)->orWhereIn('id', $caredFor))
            ->orderBy('first_name')->orderBy('last_name')
            ->get();
    }

    private function worker(Contact $by, mixed $workerId): Contact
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

    private function credit(Contact $by, Contact $worker, mixed $creditId): Contact
    {
        if ($creditId === null || $creditId === '' || (int) $creditId === $worker->id) {
            return $worker;
        }

        $credit = Gate::forUser($by)->allows('record-for-others')
            ? Contact::offerable()->find((int) $creditId)
            : self::countsFor($worker)->firstWhere('id', (int) $creditId);

        if ($credit === null) {
            throw ValidationException::withMessages(['credit_contact_id' => 'These hours can count only for someone in your household or someone you care for.']);
        }
        if ($credit->isOrganisation()) {
            throw ValidationException::withMessages(['credit_contact_id' => 'Hours cannot count for an organisation. Pick a person.']);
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
    private function workDate(mixed $raw, ?PaperSheet $sheet): CarbonImmutable
    {
        $date = null;
        if (is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            try {
                $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $raw);
                $date = $parsed !== false && $parsed->toDateString() === $raw ? $parsed : null;
            } catch (Throwable) {
                $date = null;
            }
        }
        if ($date === null) {
            throw ValidationException::withMessages(['work_date' => 'Give the date the work was done.']);
        }

        $today = CarbonImmutable::now()->startOfDay();
        if ($date > $today) {
            throw ValidationException::withMessages(['work_date' => 'Hours can be recorded only for today or earlier.']);
        }
        try {
            (new PeriodCalendar($this->settings))->containing($date);
        } catch (NoPeriodBefore $e) {
            throw ValidationException::withMessages(['work_date' => $e->getMessage()]);
        }
        if ($sheet !== null) {
            $received = CarbonImmutable::parse($sheet->received_date->toDateString());
            if (! $this->window->allows($date, $received)) {
                throw ValidationException::withMessages(['work_date' => 'Lines on this sheet can be dated from '.$this->window->earliest($received)->format('j F Y').' to '.$received->format('j F Y').', the day it was handed in.']);
            }
        } elseif (! $this->window->allows($date, $today)) {
            throw ValidationException::withMessages(['work_date' => 'Hours can be recorded from '.$this->window->earliest($today)->format('j F Y').' onwards.']);
        }

        return $date;
    }

    /** @param  ?Contact  $claimer  the worker of a board claim, who is told what is left of the day */
    private function hours(mixed $raw, CarbonImmutable $date, ?Contact $claimer = null): float
    {
        $text = is_string($raw) ? trim($raw) : (is_int($raw) || is_float($raw) ? (string) $raw : '');
        if (! is_numeric($text)) {
            throw ValidationException::withMessages(['hours' => 'Give the hours as a number, for example 2.5.']);
        }

        $hours = (float) $text;
        if ($hours <= 0) {
            throw ValidationException::withMessages(['hours' => 'The hours must be more than 0.']);
        }
        if (! preg_match('/^(\d+(\.\d{0,2})?|\.\d{1,2})$/', $text)) {
            throw ValidationException::withMessages(['hours' => 'Give the hours with at most two decimals.']);
        }

        $period = (new PeriodCalendar($this->settings))->containing($date);
        $max = WorkHoursRules::forPeriod($period, $this->settings)->maxHoursPerDay;
        if ($hours > $max) {
            throw ValidationException::withMessages(['hours' => $claimer !== null
                ? $this->doubles->claimLimit($claimer->id, $date)
                : 'At most '.self::number($max).' hours can be recorded for one day.']);
        }

        return $hours;
    }

    /**
     * Refuses a line that looks like a double unless the person ticked "These are not doubles",
     * and a day above the maximum whatever was ticked. A new task cannot have a double yet,
     * but the day total still counts. Returns whether the tick was needed and given.
     */
    private function checkDoubles(Contact $worker, Contact $credit, CarbonImmutable $date, ?Task $task, float $hours, mixed $tick, bool $claim): bool
    {
        $overTheDay = $this->doubles->overTheDay($worker->id, $date, $hours);
        // A board claim is one entry on the day the job was finished; its form says what is left of that day.
        if ($claim && $overTheDay !== null) {
            throw ValidationException::withMessages(['hours' => $this->doubles->claimLimit($worker->id, $date)]);
        }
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

        $worked = (new PeriodCalendar($this->settings))->containing($date);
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

    private function note(mixed $raw): ?string
    {
        $note = is_string($raw) ? trim($raw) : '';
        if (mb_strlen($note) > 255) {
            throw ValidationException::withMessages(['note' => 'Keep the note to 255 characters.']);
        }

        return $note === '' ? null : $note;
    }

    private function task(mixed $taskId, bool $allowBoard): Task
    {
        $task = is_numeric($taskId) ? Task::query()->with('project.group')->find((int) $taskId) : null;

        $problem = match (true) {
            $task === null => 'Pick a task from the list.',
            $task->is_board && ! $allowBoard => 'This task is a job-board job; record it from the job board.',
            $task->withdrawn_at !== null => 'This task is withdrawn, so it takes no hours.',
            $task->status === 'declined' => 'This task was declined, so it takes no hours.',
            $task->status === 'closed' => 'This task is closed, so it takes no new hours.',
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
     * @param  array<string, mixed>  $input
     * @return array{0: Project, 1: string, 2: ?string}
     */
    private function newTask(Contact $by, array $input): array
    {
        $projectId = $input['project_id'] ?? null;
        $project = is_numeric($projectId) ? Project::query()->with('group')->find((int) $projectId) : null;
        if ($project === null || $project->completed_at !== null || $project->withdrawn_at !== null || $project->group->withdrawn_at !== null) {
            throw ValidationException::withMessages(['task_id' => 'Pick a task from the list, or a group\'s project for something not on the list.']);
        }

        $name = is_string($input['new_task_name'] ?? null) ? trim($input['new_task_name']) : '';
        if ($name === '' || mb_strlen($name) > 160) {
            throw ValidationException::withMessages(['new_task_name' => 'Give the new task a name of up to 160 characters.']);
        }

        $scope = is_string($input['new_task_scope'] ?? null) ? trim($input['new_task_scope']) : '';
        if (mb_strlen($scope) > 400) {
            throw ValidationException::withMessages(['new_task_scope' => 'Keep the scope to 400 characters.']);
        }

        return [$project, $name, $scope === '' ? null : $scope];
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
