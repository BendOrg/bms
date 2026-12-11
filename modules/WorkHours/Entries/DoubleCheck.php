<?php

namespace Modules\WorkHours\Entries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;

/**
 * Looks for lines of hours that may have been recorded twice: when a new line is
 * recorded, and before billing, over the period's current entries.
 */
class DoubleCheck
{
    public function __construct(private readonly PolicySettings $settings) {}

    /**
     * Why the new line may be a double, in plain words. Empty when nothing looks wrong.
     *
     * @return list<string>
     */
    public function reasons(int $workerId, int $creditId, CarbonImmutable $date, int $taskId, float $hours): array
    {
        $reasons = [];

        $sameTaskAndDay = Entry::query()
            ->whereNull('withdrawn_at')
            ->where('credit_contact_id', $creditId)
            ->where('task_id', $taskId)
            ->whereDate('work_date', $date->toDateString())
            ->with('paperSheet')
            ->orderBy('id')
            ->get();

        foreach ($sameTaskAndDay as $entry) {
            $recorded = self::hours($entry->hours);
            $source = self::source($entry);
            if ($entry->worker_contact_id !== $workerId) {
                $reasons[] = "Someone else already recorded {$recorded} h on the same task and day for this person ({$source}).";
            } elseif (round($entry->hours, 2) === round($hours, 2)) {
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

    /**
     * The reason when the worker's day total with this line is above the day's maximum,
     * which no tick can override.
     */
    public function overTheDay(int $workerId, CarbonImmutable $date, float $hours): ?string
    {
        $total = round($this->recordedOn($workerId, $date) + $hours, 2);
        $max = $this->maxHoursPerDay($date);

        return $total > $max
            ? 'With this line, '.self::hours($total).' h would be recorded for this day, more than the '.self::hours($max).' h allowed for one day.'
            : null;
    }

    /**
     * The day's limit for a board claim, which is one entry on the day the job was finished:
     * the maximum and what is left of it for the worker on that day.
     */
    public function claimLimit(int $workerId, CarbonImmutable $date): string
    {
        $max = $this->maxHoursPerDay($date);
        $left = max(0.0, round($max - $this->recordedOn($workerId, $date), 2));

        return 'At most '.self::hours($max).' hours can be claimed for one day, and '.self::hours($left).' are left for '.$date->format('j F Y')
            .'. For a longer job, ask the group to split it into smaller jobs.';
    }

    /** The worker's current hours on the day. */
    private function recordedOn(int $workerId, CarbonImmutable $date): float
    {
        return (float) Entry::query()
            ->whereNull('withdrawn_at')
            ->where('worker_contact_id', $workerId)
            ->whereDate('work_date', $date->toDateString())
            ->sum('hours');
    }

    /**
     * The groups in a period that wait for someone to look at them: one person's current
     * entries for the same task and day, where any line is not yet kept; and one worker's
     * days above the maximum, where any line is not yet kept.
     *
     * @return list<array{kind: 'same'|'day', date: CarbonImmutable, total: float, entries: Collection<int, Entry>}>
     */
    public function waiting(Period $period): array
    {
        $entries = Entry::query()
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
                $groups[] = ['kind' => 'same', 'date' => CarbonImmutable::parse($lines->first()->work_date), 'total' => round((float) $lines->sum('hours'), 2), 'entries' => $lines->values()];
            }
        }

        $days = $entries->groupBy(fn (Entry $e) => $e->worker_contact_id.'|'.$e->work_date->toDateString());
        foreach ($days as $lines) {
            $total = round((float) $lines->sum('hours'), 2);
            if ($total > $max && $lines->contains(fn (Entry $e) => $e->double_kept_by === null)) {
                $groups[] = ['kind' => 'day', 'date' => CarbonImmutable::parse($lines->first()->work_date), 'total' => $total, 'entries' => $lines->values()];
            }
        }

        usort($groups, fn (array $a, array $b) => [$a['date']->toDateString(), $a['kind']] <=> [$b['date']->toDateString(), $b['kind']]);

        return $groups;
    }

    /** Where a line came from: "online", or the paper sheet it was entered from. */
    public static function source(Entry $entry): string
    {
        return $entry->paper_sheet_id === null ? 'online' : 'paper sheet '.$entry->paperSheet->ref;
    }

    private function maxHoursPerDay(CarbonImmutable $date): float
    {
        $period = (new PeriodCalendar($this->settings))->containing($date);

        return WorkHoursRules::forPeriod($period, $this->settings)->maxHoursPerDay;
    }

    private static function hours(float $value): string
    {
        return RecordEntry::number($value);
    }
}
