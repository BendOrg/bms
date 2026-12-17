<?php

namespace Modules\Register\Http\Requests;

use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Modules\Register\Models\Occupancy;

/**
 * A new expected end for a stay (#325), stated once for the officer's and the owner's forms. It is a date
 * on or after the moving-in date; an owner's is also on or after today, as an owner records what happens
 * from now on and leaves corrections of the past to the officers.
 */
final class StayEndRules
{
    /** @return array{expected_until: string} */
    public static function validate(Request $request, Occupancy $stay, ?string $notBefore = null): array
    {
        $in = $stay->getAttribute('moved_in');
        $movedIn = $in instanceof CarbonInterface ? $in->toDateString() : (string) $in;
        $earliest = $notBefore !== null && $notBefore > $movedIn ? $notBefore : $movedIn;
        $tooEarly = $earliest === $movedIn
            ? "The expected end cannot be before the moving-in date ({$movedIn})."
            : "The expected end cannot be before today ({$earliest}). Ask whoever keeps the register to correct an earlier date.";

        /** @var array{expected_until: string} */
        return $request->validate([
            'expected_until' => ['required', 'date_format:Y-m-d', "after_or_equal:{$earliest}"],
        ], [
            'expected_until.required' => 'Give the expected end as year-month-day.',
            'expected_until.date_format' => 'Give the expected end as year-month-day.',
            'expected_until.after_or_equal' => $tooEarly,
        ]);
    }
}
