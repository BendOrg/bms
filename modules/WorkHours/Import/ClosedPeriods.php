<?php

namespace Modules\WorkHours\Import;

use Carbon\CarbonImmutable;
use Modules\WorkHours\Obligations\Period;

/**
 * Which new periods the closed old periods mark billed, and which old periods do not fit the new ones. The old
 * periods were entered by hand; the new ones follow from the policy. Pure: no database. Dates are Y-m-d, both
 * ends inclusive.
 */
final class ClosedPeriods
{
    /**
     * The new periods to mark billed: at least one old period overlaps it, and every old period that does is closed.
     *
     * @param  list<array{start:string,end:string,closed:bool}>  $old
     * @param  list<Period>  $new
     * @return list<Period>
     */
    public static function toMark(array $old, array $new): array
    {
        $marked = [];
        foreach ($new as $period) {
            $overlapping = array_filter($old, fn (array $o): bool => self::overlaps($o, $period));
            if ($overlapping !== [] && array_filter($overlapping, fn (array $o): bool => ! $o['closed']) === []) {
                $marked[] = $period;
            }
        }

        return $marked;
    }

    /**
     * The first day of the oldest period still open after the import: the day after the last one marked billed, as
     * nothing may change in a period before it (#449). Null when none is marked.
     *
     * @param  list<Period>  $marked  toMark(), in order
     */
    public static function oldestOpenDay(array $marked): ?CarbonImmutable
    {
        return $marked === [] ? null : $marked[count($marked) - 1]->end->addDay()->startOfDay();
    }

    /**
     * The old periods that are not exactly one new period, as "start to end".
     *
     * @param  list<array{start:string,end:string,closed:bool}>  $old
     * @param  list<Period>  $new
     * @return list<string>
     */
    public static function misfits(array $old, array $new): array
    {
        $exact = [];
        foreach ($new as $period) {
            $exact[$period->start->toDateString().'|'.$period->end->toDateString()] = true;
        }

        $misfits = [];
        foreach ($old as $o) {
            if (! isset($exact[$o['start'].'|'.$o['end']])) {
                $misfits[] = "{$o['start']} to {$o['end']}";
            }
        }

        return $misfits;
    }

    /** @param  array{start:string,end:string,closed:bool}  $old */
    private static function overlaps(array $old, Period $period): bool
    {
        return $old['start'] <= $period->end->toDateString() && $old['end'] >= $period->start->toDateString();
    }
}
