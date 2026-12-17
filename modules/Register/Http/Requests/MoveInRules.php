<?php

namespace Modules\Register\Http\Requests;

use Carbon\CarbonInterface;
use Illuminate\Validation\Rule;

/**
 * The role, moving-in date and expected end of a move-in, with their messages, stated once for the
 * officer's and the owner's move-in forms (#189). The moving-in date is at most a year ahead ($latest);
 * an owner's may not be before their ownership began ($since). A visitor or house-sitter needs an
 * expected end, on or after the moving-in date. Each form adds its own fields (who moves in, the household).
 */
final class MoveInRules
{
    /**
     * @param  list<string>  $roles  the roles the form offers
     * @return array<string, list<mixed>>
     */
    public static function rules(array $roles, string $latest, ?CarbonInterface $since = null): array
    {
        return [
            'role' => ['required', Rule::in($roles)],
            'moved_in' => ['required', 'date_format:Y-m-d', ...($since === null ? [] : ["after_or_equal:{$since->toDateString()}"]), "before_or_equal:{$latest}"],
            'expected_until' => ['nullable', 'required_if:role,visitor,house_sitter', 'date_format:Y-m-d', 'after_or_equal:moved_in'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(string $latest, ?CarbonInterface $since = null): array
    {
        return [
            'role.required' => 'Choose how they live here.',
            'role.in' => 'Choose how they live here.',
            'moved_in.required' => 'Give the moving-in date as year-month-day.',
            'moved_in.date_format' => 'Give the moving-in date as year-month-day.',
            'moved_in.before_or_equal' => 'The moving-in date can be at most a year from today ('.$latest.').',
            ...($since === null ? [] : [
                'moved_in.after_or_equal' => 'The moving-in date cannot be before you became owner of this lot ('.$since->format('j M Y').'). Ask whoever keeps the register to record an earlier move.',
            ]),
            'expected_until.required_if' => 'A visitor or house-sitter needs an expected end date.',
            'expected_until.date_format' => 'Give the date as year-month-day.',
            'expected_until.after_or_equal' => 'The expected end cannot be before the moving-in date.',
        ];
    }
}
