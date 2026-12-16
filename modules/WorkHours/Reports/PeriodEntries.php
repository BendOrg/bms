<?php

namespace Modules\WorkHours\Reports;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\Period;

/**
 * The entries that count in a period: one definition for the period facts, the reports and My hours.
 */
final class PeriodEntries
{
    /** @return Builder<Entry> the current entries that count in the period */
    public static function query(Period $p): Builder
    {
        return self::countsIn(Entry::current(), $p);
    }

    /**
     * Narrows a query to the entries that count in the period: carried into it, or worked in it
     * and not carried elsewhere. Withdrawn entries are left to the caller.
     *
     * @param  Builder<Entry>  $query
     * @return Builder<Entry>
     */
    public static function countsIn(Builder $query, Period $p): Builder
    {
        $start = $p->start->toDateString();
        $end = $p->end->toDateString();

        return $query->where(fn (Builder $q) => $q->where('count_in_period', $start)
            ->orWhere(fn (Builder $q) => $q->whereNull('count_in_period')->whereBetween('work_date', [$start, $end])));
    }

    /**
     * The current entries that count in the period or were worked in it, with their task, people and sheet:
     * the period overview reads them once for its facts, its doubles and its unapproved hours (#208).
     * counts() and workedIn() pick each reader's own from them.
     *
     * @return Collection<int, Entry>
     */
    public static function countingOrWorkedIn(Period $p): Collection
    {
        $start = $p->start->toDateString();

        return Entry::current()
            ->where(fn (Builder $q) => $q->where('count_in_period', $start)->orWhereBetween('work_date', [$start, $p->end->toDateString()]))
            ->with(['task.project.group.parent', 'paperSheet', 'worker', 'creditTo'])
            ->orderBy('id')
            ->get();
    }

    /** Whether the entry counts in the period, as countsIn() decides it in the database. */
    public static function counts(Entry $entry, Period $p): bool
    {
        /** @var ?CarbonInterface $countIn */
        $countIn = $entry->count_in_period;

        return $countIn !== null
            ? $countIn->toDateString() === $p->start->toDateString()
            : self::workedIn($entry, $p);
    }

    public static function workedIn(Entry $entry, Period $p): bool
    {
        $day = self::workDay($entry);

        return $day >= $p->start->toDateString() && $day <= $p->end->toDateString();
    }

    /** The day the entry was worked, as Y-m-d. */
    public static function workDay(Entry $entry): string
    {
        /** @var CarbonInterface $day */
        $day = $entry->work_date;

        return $day->toDateString();
    }
}
