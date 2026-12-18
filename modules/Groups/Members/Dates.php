<?php

namespace Modules\Groups\Members;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Core\Support\BendDate;
use Modules\Groups\Models\Group;
use Throwable;

/**
 * The rules for the days a membership or a role runs (#367). The start may be back-dated without limit, but not
 * into the future and not before the group was added; the end (the last day) is today unless given, may be
 * back-dated, but not before the start and not into the future. There is no limit on how far back: a limit would
 * be a policy setting, and nobody has asked for one. Each refusal names its field, `from` or `until`.
 */
final class Dates
{
    /** @return string the start as Y-m-d */
    public static function from(?string $from, Group $group): string
    {
        $today = BendDate::todayString();
        $day = self::day($from, 'from') ?? $today;
        if ($day > $today) {
            throw ValidationException::withMessages(['from' => 'The start cannot be in the future.']);
        }
        if ($day < BendDate::dayOf($group->getAttribute('created_at'))) {
            throw ValidationException::withMessages(['from' => 'The start cannot be before the group was added.']);
        }

        return $day;
    }

    /** @return string the last day as Y-m-d, for a record that started on $start (Y-m-d) */
    public static function until(?string $until, string $start): string
    {
        $today = BendDate::todayString();
        $day = self::day($until, 'until') ?? $today;
        if ($day > $today) {
            throw ValidationException::withMessages(['until' => 'The end cannot be in the future.']);
        }
        if ($day < $start) {
            throw ValidationException::withMessages(['until' => 'The end cannot be before the start.']);
        }

        return $day;
    }

    /** The day given as Y-m-d, or null when none is given. */
    private static function day(?string $value, string $field): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, BendDate::TIMEZONE);
        } catch (Throwable) {
            $day = null;
        }
        if (! $day instanceof CarbonImmutable || $day->toDateString() !== $value) {
            throw ValidationException::withMessages([$field => 'Give the day as a date, such as 2027-01-31.']);
        }

        return $value;
    }
}
