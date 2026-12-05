<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;

/**
 * Counting whole days in ranges, both ends included.
 */
final class Days
{
    /**
     * Days covered by the ranges, overlapping days counted once.
     *
     * @param  list<array{CarbonImmutable, CarbonImmutable}>  $ranges
     */
    public static function union(array $ranges): int
    {
        $days = 0;
        foreach (self::merge($ranges) as [$from, $to]) {
            $days += self::between($from, $to);
        }

        return $days;
    }

    /**
     * The ranges sorted and joined where they overlap or touch, with empty ones dropped.
     *
     * @param  list<array{CarbonImmutable, CarbonImmutable}>  $ranges
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    public static function merge(array $ranges): array
    {
        $ranges = array_values(array_filter(
            array_map(fn (array $r): array => [$r[0]->startOfDay(), $r[1]->startOfDay()], $ranges),
            fn (array $r): bool => $r[0] <= $r[1],
        ));
        usort($ranges, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];
        foreach ($ranges as [$from, $to]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $from <= $merged[$last][1]->addDay()) {
                if ($to > $merged[$last][1]) {
                    $merged[$last][1] = $to;
                }

                continue;
            }
            $merged[] = [$from, $to];
        }

        return $merged;
    }

    /**
     * Each range cut to fit between two days; ranges outside are dropped.
     *
     * @param  list<array{CarbonImmutable, CarbonImmutable}>  $ranges
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    public static function clip(array $ranges, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $clipped = [];
        foreach ($ranges as [$start, $end]) {
            $start = $start->max($from);
            $end = $end->min($to);
            if ($start <= $end) {
                $clipped[] = [$start, $end];
            }
        }

        return $clipped;
    }

    /** Days from one day to another, both counted; 0 when the second is before the first. */
    public static function between(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();

        return $to < $from ? 0 : (int) round($from->diffInDays($to)) + 1;
    }
}
