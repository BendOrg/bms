<?php

namespace App\View;

use InvalidArgumentException;

/**
 * The four tones of the Bend palette and the classes each draws with (#218): the dot before a heading, the
 * coloured top edge of a card or tile, and a tile's wash and figure. Every component that takes a `tone` reads
 * it here, so the map exists once. The class names are written out in full, so Tailwind finds them.
 */
final class Tone
{
    private const CLASSES = [
        'orange' => [
            'dot' => 'bg-bend-orange-bright',
            'top' => 'border-t-bend-orange-bright',
            'wash' => 'bg-linear-to-b from-bend-orange-light to-white to-60%',
            'figure' => '[&_b]:text-bend-ink',
        ],
        'teal' => [
            'dot' => 'bg-bend-teal',
            'top' => 'border-t-bend-teal',
            'wash' => 'bg-linear-to-b from-bend-teal-light to-white to-60%',
            'figure' => '[&_b]:text-bend-teal',
        ],
        'amber' => [
            'dot' => 'bg-bend-amber',
            'top' => 'border-t-bend-amber',
            'wash' => 'bg-linear-to-b from-bend-amber-light to-white to-60%',
            'figure' => '[&_b]:text-bend-amber-ink',
        ],
        'leaf' => [
            'dot' => 'bg-bend-leaf',
            'top' => 'border-t-bend-leaf',
            'wash' => 'bg-linear-to-b from-bend-leaf-light to-white to-60%',
            'figure' => '[&_b]:text-bend-leaf-dark',
        ],
    ];

    /** The dot before a heading. */
    public static function dot(string $tone): string
    {
        return self::of($tone)['dot'];
    }

    /** The coloured top edge of a card or tile. */
    public static function top(string $tone): string
    {
        return self::of($tone)['top'];
    }

    /** A tile: its top edge, its wash and the colour of its figure. */
    public static function tile(string $tone): string
    {
        $classes = self::of($tone);

        return $classes['top'].' '.$classes['wash'].' '.$classes['figure'];
    }

    /**
     * An action tile (<x-action-tile>): its border, wash and text, and the round badge behind its icon. Each pair
     * of text and wash passes AA contrast; the white icon is decoration.
     *
     * @return array{box: string, badge: string}
     */
    public static function action(string $tone): array
    {
        self::of($tone);

        return [
            'orange' => ['box' => 'border-bend-orange bg-bend-orange-light text-bend-orange-dark hover:bg-bend-peach', 'badge' => 'bg-bend-orange'],
            'teal' => ['box' => 'border-bend-teal bg-bend-teal-light text-bend-teal-dark hover:bg-bend-teal/15', 'badge' => 'bg-bend-teal'],
            'amber' => ['box' => 'border-bend-amber bg-bend-amber-light text-bend-amber-ink hover:bg-bend-butter', 'badge' => 'bg-bend-amber-ink'],
            'leaf' => ['box' => 'border-bend-leaf bg-bend-leaf-light text-bend-leaf-dark hover:bg-bend-leaf/20', 'badge' => 'bg-bend-leaf-dark'],
        ][$tone];
    }

    /** A rounded dropdown that picks what a page shows (<x-pill-select>): its border, wash and text. */
    public static function pill(string $tone): string
    {
        self::of($tone);

        return [
            'orange' => 'border-bend-orange bg-bend-orange-light text-bend-orange-dark',
            'teal' => 'border-bend-teal bg-bend-teal-light text-bend-teal-dark',
            'amber' => 'border-bend-amber bg-bend-amber-light text-bend-amber-ink',
            'leaf' => 'border-bend-leaf bg-bend-leaf-light text-bend-leaf-dark',
        ][$tone];
    }

    /** @return array{dot: string, top: string, wash: string, figure: string} */
    private static function of(string $tone): array
    {
        return self::CLASSES[$tone] ?? throw new InvalidArgumentException("Unknown tone '{$tone}'");
    }
}
