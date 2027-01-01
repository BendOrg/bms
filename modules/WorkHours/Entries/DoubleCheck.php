<?php

namespace Modules\WorkHours\Entries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Values\Hours;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\PeriodEntries;

/**
 * Looks for lines of hours that may have been recorded twice: when a new line is
 * recorded, and before billing, over the period's current entries.
 */
class DoubleCheck
{
    public function __construct(
        private readonly PolicySettings $settings,
        private readonly PeriodCalendar $calendar,
        private readonly RegisterReader $register,
    ) {}

    /**
     * Why the new line may be a double, in plain words. Empty when nothing looks wrong. Someone who gives hours to
     * a neighbour learns only that there may be some already, not how many or where from (#477).
     *
     * @return list<string>
     */
    public function reasons(Contact $by, int $workerId, int $creditId, CarbonImmutable $date, int $taskId, float $hours): array
    {
        $reasons = [];

        $sameTaskAndDay = Entry::query()
            ->whereNull('withdrawn_at')
            ->where('credit_contact_id', $creditId)
            ->where('task_id', $taskId)
            ->where('work_date', $date->toDateString())
            ->with('paperSheet')
            ->orderBy('id')
            ->get();

        $seesPerson = $sameTaskAndDay->isNotEmpty() && $this->seesHoursOf($by, $creditId, $date);

        foreach ($sameTaskAndDay as $entry) {
            if (! $seesPerson && ! in_array($by->id, [$entry->worker_contact_id, $entry->entered_by], true)) {
                $reasons[] = 'Hours on the same task and day may already be recorded for this person.';

                continue;
            }
            $recorded = Format::hours($entry->hours);
            $source = $entry->source();
            if ($entry->worker_contact_id !== $workerId) {
                $reasons[] = "Someone else already recorded {$recorded} h on the same task and day for this person ({$source}).";
            } elseif ($entry->hoursValue()->equals(Hours::fromFloat($hours))) {
                $reasons[] = "This exact line, {$recorded} h on the same task and day, is already recorded ({$source}).";
            } else {
                $reasons[] = "{$recorded} h on the same task and day are already recorded ({$source}) – a correction, or extra time?";
            }
        }

        $overTheDay = $this->overTheDay($workerId, $date, $hours);
        if ($overTheDay !== null) {
            $reasons[] = $overTheDay;
        }

        return array_values(array_unique($reasons));
    }

    /** Whether the person recording may know the other's hours: their own, a housemate's, someone's they care for, or by their work. */
    private function seesHoursOf(Contact $by, int $personId, CarbonImmutable $date): bool
    {
        return $by->id === $personId
            || Gate::forUser($by)->any(['record-for-others', 'manage-paper-sheets', 'view-wh-lot-hours'])
            || in_array($personId, $this->register->housemateIds($by->id, $date), true)
            || $by->isCarerOf(Contact::query()->findOrFail($personId));
    }

    /**
     * The reason when the worker's day total with this line is above the day's maximum,
     * which no tick can override.
     */
    public function overTheDay(int $workerId, CarbonImmutable $date, float $hours): ?string
    {
        $total = $this->recordedOn($workerId, $date)->plus(Hours::fromFloat($hours));
        $max = $this->maxHoursPerDay($date);

        return $total->greaterThan($max)
            ? 'With this line, '.Format::hours($total).' h would be recorded for this day, more than the '.Format::hours($max).' h allowed for one day.'
            : null;
    }

    /** The worker's current hours on the day. */
    private function recordedOn(int $workerId, CarbonImmutable $date): Hours
    {
        return Hours::fromFloat((float) Entry::query()
            ->whereNull('withdrawn_at')
            ->where('worker_contact_id', $workerId)
            ->where('work_date', $date->toDateString())
            ->sum('hours'));
    }

    /**
     * The groups in a period that wait for someone to look at them: one person's current
     * entries for the same task and day, where any line is not yet kept; and one worker's
     * days above the maximum, where any line is not yet kept.
     *
     * @param  ?Collection<int, Entry>  $read  the period's entries when the caller has read them already
     *                                         (PeriodEntries::countingOrWorkedIn()); otherwise they are read here
     * @return list<array{kind: 'same'|'day', date: CarbonImmutable, total: float, entries: Collection<int, Entry>}>
     */
    public function waiting(Period $period, ?Collection $read = null): array
    {
        $entries = $read !== null
            ? $read->filter(fn (Entry $e): bool => PeriodEntries::workedIn($e, $period))
                ->sortBy([fn (Entry $a, Entry $b): int => [PeriodEntries::workDay($a), $a->id] <=> [PeriodEntries::workDay($b), $b->id]])
                ->values()
            : Entry::query()
                ->whereNull('withdrawn_at')
                ->whereBetween('work_date', [$period->start->toDateString(), $period->end->toDateString()])
                ->with(['paperSheet', 'worker', 'creditTo', 'task.project.group.parent'])
                ->orderBy('work_date')
                ->orderBy('id')
                ->get();

        $max = WorkHoursRules::forPeriod($period, $this->settings)->maxHoursPerDay;
        $groups = [];

        $same = $entries->groupBy(fn (Entry $e) => $e->credit_contact_id.'|'.$e->work_date->toDateString().'|'.$e->task_id);
        foreach ($same as $lines) {
            if ($lines->count() > 1 && $lines->contains(fn (Entry $e) => $e->double_kept_by === null)) {
                $groups[] = ['kind' => 'same', 'date' => CarbonImmutable::parse($lines->first()->work_date), 'total' => self::total($lines)->toFloat(), 'entries' => $lines->values()];
            }
        }

        $days = $entries->groupBy(fn (Entry $e) => $e->worker_contact_id.'|'.$e->work_date->toDateString());
        foreach ($days as $lines) {
            $total = self::total($lines);
            if ($total->greaterThan($max) && $lines->contains(fn (Entry $e) => $e->double_kept_by === null)) {
                $groups[] = ['kind' => 'day', 'date' => CarbonImmutable::parse($lines->first()->work_date), 'total' => $total->toFloat(), 'entries' => $lines->values()];
            }
        }

        usort($groups, fn (array $a, array $b) => [$a['date']->toDateString(), $a['kind']] <=> [$b['date']->toDateString(), $b['kind']]);

        return $groups;
    }

    /** @param  Collection<int, Entry>  $lines */
    private static function total(Collection $lines): Hours
    {
        return Hours::sum($lines->map(fn (Entry $e): Hours => $e->hoursValue()));
    }

    private function maxHoursPerDay(CarbonImmutable $date): Hours
    {
        $period = $this->calendar->containing($date);

        return WorkHoursRules::forPeriod($period, $this->settings)->maxHoursPerDay;
    }
}
