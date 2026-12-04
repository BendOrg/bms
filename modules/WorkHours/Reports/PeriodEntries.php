<?php

namespace Modules\WorkHours\Reports;

use Illuminate\Database\Eloquent\Builder;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\Period;

/**
 * The current entries that count in a period, found the same way the period facts find them.
 */
final class PeriodEntries
{
    /** @return Builder<Entry> */
    public static function query(Period $p): Builder
    {
        $start = $p->start->toDateString();
        $end = $p->end->toDateString();

        return Entry::current()
            ->where(fn (Builder $q) => $q->where('count_in_period', $start)
                ->orWhere(fn (Builder $q) => $q->whereNull('count_in_period')->whereBetween('work_date', [$start, $end])));
    }
}
