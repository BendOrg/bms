<?php

namespace Modules\WorkHours\Reports;

use Illuminate\Database\Eloquent\Builder;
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
}
