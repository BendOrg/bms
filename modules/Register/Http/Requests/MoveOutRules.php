<?php

namespace Modules\Register\Http\Requests;

use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Modules\Register\Models\Occupancy;

/**
 * The moving-out date and note, stated once for the officer's, the owner's and the resident's own move-out
 * forms (#189). The date lies between the day the stay began and today. It is not a form request: each
 * form first finds the stay (and refuses one it may not end), and the rule needs that stay's start.
 */
final class MoveOutRules
{
    /**
     * Validates the posted move-out of the stay (throwing as a failed validation does).
     *
     * @param  bool  $own  whether the person records their own move-out, so the message says "you"
     * @return array{moved_out: string, notes?: ?string}
     */
    public static function validate(Request $request, Occupancy $stay, string $today, bool $own = false): array
    {
        $movedIn = self::ymd($stay->moved_in);
        $who = $own ? 'you' : 'they';

        /** @var array{moved_out: string, notes?: ?string} */
        return $request->validate([
            'moved_out' => ['required', 'date_format:Y-m-d', "after_or_equal:{$movedIn}", "before_or_equal:{$today}"],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'moved_out.required' => 'Give the moving-out date as year-month-day.',
            'moved_out.date_format' => 'Give the moving-out date as year-month-day.',
            'moved_out.after_or_equal' => "The moving-out date is before the day {$who} moved in ({$movedIn}).",
            'moved_out.before_or_equal' => 'The moving-out date cannot be after today ('.$today.').',
        ]);
    }

    /** A cast date column as Y-m-d. */
    private static function ymd(mixed $date): string
    {
        return $date instanceof CarbonInterface ? $date->toDateString() : (string) $date;
    }
}
