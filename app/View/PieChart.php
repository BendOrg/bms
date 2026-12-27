<?php

namespace App\View;

/**
 * The slices of a pie (#415): each part's share, its colour and the outline <x-pie-chart> draws, worked out
 * here so the view only draws. The pie is 100 units square, centred on (50,50), radius 45. The slices go round
 * clockwise from twelve o'clock, largest first, and Other last.
 *
 * However many parts come, up to eight each get a slice of their own: the eight categorical colours below,
 * checked for colour-blind readers, given in the order the parts come (so a group keeps its colour when the
 * hours change which is largest) and never cycled. A ninth part and beyond would need a
 * colour nobody can tell apart, so past eight the seven largest keep their slices and the rest share one
 * slice, Other, in grey. Their contrast with white is low, so the pie always comes with its legend.
 */
final class PieChart
{
    public const COLOURS = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'];

    public const OTHER = '#8a8f98';

    private const MOST_SLICES = 8;

    private const RADIUS = 45;

    /**
     * @param  list<array{label: string, value: float}>  $parts  in a fixed order (it decides the colours), any number
     * @return list<array{label: string, value: float, percent: int, colour: string, path: ?string}> a null path
     *                                                                                               is the whole circle
     */
    public static function slices(array $parts): array
    {
        $parts = array_map(
            fn (array $part): array => $part + ['other' => false],
            array_values(array_filter($parts, fn (array $part): bool => $part['value'] > 0)),
        );
        if (count($parts) > self::MOST_SLICES) {
            $parts = self::foldTail($parts);
        }
        foreach ($parts as $i => $part) {
            $parts[$i]['colour'] = $part['other'] ? self::OTHER : self::COLOURS[$i];
        }
        // Largest first, keeping the given order between equals; Other last however large.
        $order = array_keys($parts);
        usort($order, fn (int $a, int $b): int => [$parts[$a]['other'], $parts[$b]['value'], $a] <=> [$parts[$b]['other'], $parts[$a]['value'], $b]);
        $parts = array_map(fn (int $i): array => $parts[$i], $order);

        $total = array_sum(array_column($parts, 'value'));
        if ($total <= 0) {
            return [];
        }

        $percents = self::percents(array_column($parts, 'value'), $total);
        $slices = [];
        $from = 0.0;
        foreach ($parts as $i => $part) {
            $to = $from + $part['value'] / $total;
            $slices[] = [
                'label' => $part['label'],
                'value' => $part['value'],
                'percent' => $percents[$i],
                'colour' => $part['colour'],
                'path' => count($parts) === 1 ? null : self::path($from, $to),
            ];
            $from = $to;
        }

        return $slices;
    }

    /**
     * The seven largest parts in their own order, then Other with the rest.
     *
     * @param  list<array{label: string, value: float, other: bool}>  $parts
     * @return list<array{label: string, value: float, other: bool}>
     */
    private static function foldTail(array $parts): array
    {
        $byValue = $parts;
        uasort($byValue, fn (array $a, array $b): int => $b['value'] <=> $a['value']);
        $keep = array_slice(array_keys($byValue), 0, self::MOST_SLICES - 1);
        sort($keep);

        $kept = array_map(fn (int $i): array => $parts[$i], $keep);
        $rest = array_diff_key($parts, array_flip($keep));
        $kept[] = ['label' => 'Other', 'value' => array_sum(array_column($rest, 'value')), 'other' => true];

        return $kept;
    }

    /**
     * Whole percentages that add up to 100: each rounded down, then the largest remainders take the points left.
     *
     * @param  list<float>  $values
     * @return list<int>
     */
    private static function percents(array $values, float $total): array
    {
        $exact = array_map(fn (float $v): float => $v / $total * 100, $values);
        $percents = array_map(fn (float $e): int => (int) floor($e), $exact);
        $left = 100 - array_sum($percents);
        $remainders = array_map(fn (float $e, int $p): float => $e - $p, $exact, $percents);
        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, $left) as $i) {
            $percents[$i]++;
        }

        return $percents;
    }

    /** The outline of the slice from one share of the way round to another, both between 0 and 1. */
    private static function path(float $from, float $to): string
    {
        [$x1, $y1] = self::point($from);
        [$x2, $y2] = self::point($to);
        $large = $to - $from > 0.5 ? 1 : 0;

        return "M50,50 L{$x1},{$y1} A".self::RADIUS.','.self::RADIUS." 0 {$large},1 {$x2},{$y2} Z";
    }

    /** @return array{string, string} the point on the rim this share of the way round, clockwise from the top */
    private static function point(float $share): array
    {
        $angle = 2 * M_PI * $share;

        return [self::number(50 + self::RADIUS * sin($angle)), self::number(50 - self::RADIUS * cos($angle))];
    }

    private static function number(float $value): string
    {
        $rounded = round($value, 2);

        return rtrim(rtrim(number_format(abs($rounded) < 0.005 ? 0.0 : $rounded, 2, '.', ''), '0'), '.');
    }
}
