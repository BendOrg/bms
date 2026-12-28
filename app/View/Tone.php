<?php

namespace App\View;

use InvalidArgumentException;

/**
 * The four tones of the Bend palette and the classes each draws with (#218): the dot before a heading, the
 * coloured top edge of a card or tile, and a tile's wash and figure. Every component that takes a `tone` reads
 * it here, so the map exists once. The blend behind each tone is a utility in app.css (#438): orange to amber,
 * aqua to ice (teal), amber to butter, and butter to aqua (leaf). The class names are written out in full, so
 * Tailwind finds them.
 */
final class Tone
{
    /** The ink of a tile's figure. */
    private const FIGURES = [
        'orange' => '[&_b]:text-bend-ink',
        'teal' => '[&_b]:text-bend-teal',
        'amber' => '[&_b]:text-bend-amber-ink',
        'leaf' => '[&_b]:text-bend-leaf-dark',
    ];

    private const BLENDS = [
        'orange' => 'tone-orange',
        'teal' => 'tone-teal',
        'amber' => 'tone-amber',
        'leaf' => 'tone-leaf',
    ];

    /** The dot before a heading. */
    public static function dot(string $tone): string
    {
        return self::of($tone).' bg-tone';
    }

    /** The coloured top edge of a card or tile. */
    public static function top(string $tone): string
    {
        return self::of($tone).' tone-edge';
    }

    /** A tile: its top edge, its wash and the colour of its figure. */
    public static function tile(string $tone): string
    {
        return self::top($tone).' tone-wash '.self::FIGURES[$tone];
    }

    /**
     * An action tile (<x-action-tile>): its blend and text, and the round badge behind its icon. The text passes AA
     * contrast on both ends of the blend; the white icon is decoration.
     *
     * @return array{box: string, badge: string}
     */
    public static function action(string $tone): array
    {
        self::of($tone);

        return [
            'orange' => ['box' => self::BLENDS['orange'].' bg-tone text-bend-ink', 'badge' => 'bg-bend-orange'],
            'teal' => ['box' => self::BLENDS['teal'].' bg-tone text-bend-teal-dark', 'badge' => 'bg-bend-teal'],
            'amber' => ['box' => self::BLENDS['amber'].' bg-tone text-bend-ink', 'badge' => 'bg-bend-amber-ink'],
            'leaf' => ['box' => self::BLENDS['leaf'].' bg-tone text-bend-leaf-dark', 'badge' => 'bg-bend-leaf-dark'],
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
            'leaf' => 'border-bend-aqua-edge bg-bend-leaf-light text-bend-leaf-dark',
        ][$tone];
    }

    /** The utility in app.css that names the tone's blend. */
    private static function of(string $tone): string
    {
        return self::BLENDS[$tone] ?? throw new InvalidArgumentException("Unknown tone '{$tone}'");
    }
}
