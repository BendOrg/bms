<?php

namespace Modules\WorkHours\Entries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Values\Hours;
use Modules\Groups\Api\Groups;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\EntryQuestion;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\PeriodCalendar;

/**
 * Corrects the day, the hours or the note of an entry (#452). An entry is never edited: the old one is withdrawn with
 * the reason, and the right one is recorded in its place, on the same task and for the same people. It works after the
 * recording cut-off, since an officer asked for it, but never in a billed period, and the work stays in its period.
 */
final class CorrectEntry
{
    public function __construct(
        private readonly BilledPeriods $billed,
        private readonly PeriodCalendar $calendar,
        private readonly DoubleCheck $doubles,
        private readonly Groups $groups,
        private readonly RegisterReader $register,
    ) {}

    /** @param  array<string, mixed>  $input  work_date, hours and note, checked by EntryRules */
    public function correct(Contact $by, Entry $entry, array $input, string $reason): Entry
    {
        return DB::transaction(function () use ($by, $entry, $input, $reason): Entry {
            // The worker's row first, as RecordEntry locks it: two lines for one day then wait for each other (#203).
            Contact::query()->whereKey($entry->worker_contact_id)->lockForUpdate()->first(['id']);
            $old = Entry::query()->with('task.project')->lockForUpdate()->findOrFail($entry->id);
            if ($old->getAttribute('withdrawn_at') !== null || $old->getAttribute('double_kept_by') !== null) {
                throw self::refused('reason', 'This entry was withdrawn or accepted already.');
            }
            $bill = $this->billed->billedForEntry($old);
            if ($bill !== null) {
                $this->billed->refuse($bill, 'reason', 'Correcting this entry');
            }

            $was = CarbonImmutable::parse((string) $old->getAttribute('work_date'))->startOfDay();
            $date = CarbonImmutable::parse((string) $input['work_date'])->startOfDay();
            $hours = Hours::fromFloat((float) $input['hours']);
            $note = is_string($input['note'] ?? null) && $input['note'] !== '' ? $input['note'] : null;
            if ($date->equalTo($was) && $hours->equals($old->hoursValue()) && $note === $old->getAttribute('note')) {
                throw self::refused('hours', 'Nothing is different yet. Change the day, the hours or the note.');
            }
            $this->checkDay($old, $was, $date);

            $question = EntryQuestion::query()->open()->where('entry_id', $old->id)->first();
            $old->withdraw('Corrected: '.$reason);

            // With the old line gone, the day may not go over its maximum; fewer hours on the same day always may.
            if (! $date->equalTo($was) || $hours->greaterThan($old->hoursValue())) {
                $overTheDay = $this->doubles->overTheDay((int) $old->getAttribute('worker_contact_id'), $date, $hours->toFloat());
                if ($overTheDay !== null) {
                    throw self::refused('hours', $overTheDay);
                }
            }

            $new = new Entry;
            $new->forceFill([
                'worker_contact_id' => $old->getAttribute('worker_contact_id'),
                'credit_contact_id' => $old->getAttribute('credit_contact_id'),
                'task_id' => $old->getAttribute('task_id'),
                'work_date' => $date->toDateString(),
                'hours' => $hours->toFloat(),
                'note' => $note,
                'count_in_period' => $old->getRawOriginal('count_in_period'),
                'entered_by' => $by->id,
            ])->save();

            $question?->forceFill([
                'answer' => $reason, 'answered_by' => $by->id, 'answered_at' => now(), 'replacement_entry_id' => $new->id,
            ])->save();

            return $new;
        });
    }

    /** Another day must be in the same period and not ahead, and the people must fit the day as when recording (#394, #417). */
    private function checkDay(Entry $entry, CarbonImmutable $was, CarbonImmutable $date): void
    {
        if ($date->equalTo($was)) {
            return;
        }
        if ($date > CarbonImmutable::now()->startOfDay()) {
            throw self::refused('work_date', 'Hours can be recorded only for today or earlier.');
        }
        $period = $this->calendar->containing($was);
        try {
            $same = $this->calendar->containing($date)->key() === $period->key();
        } catch (NoPeriodBefore) {
            $same = false;
        }
        if (! $same) {
            throw self::refused('work_date', 'Pick a day in '.$period->label().', the period the entry is in.');
        }
        $worker = (int) $entry->getAttribute('worker_contact_id');
        /** @var Task $task */
        $task = $entry->task;
        if (! $this->groups->isMemberOn($worker, (int) $task->project->getAttribute('group_id'), $date)) {
            throw self::refused('work_date', 'The person who did the work was not a member of the task\'s group on '.Format::dateLong($date).'.');
        }
        $credit = (int) $entry->getAttribute('credit_contact_id');
        if ($credit !== $worker && ! RecordEntry::owingOn($this->register, $date)->whereKey($credit)->exists()) {
            throw self::refused('work_date', 'These hours can count only for someone who lived at Bend or owned a lot there on that day.');
        }
    }

    private static function refused(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => $message]);
    }
}
