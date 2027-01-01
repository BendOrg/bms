<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Support\Str;

/** When two pieces of typed text name the same work: whatever the case, the spacing or the end punctuation (#442). */
final class TaskWords
{
    /** The text as it is compared. */
    public static function key(?string $text): string
    {
        return rtrim(mb_strtolower(Str::squish((string) $text)), ' .,;:!…');
    }

    public static function same(?string $one, ?string $other): bool
    {
        return self::key($one) === self::key($other);
    }

    /** No letter and no digit: blank, or a dash typed to get past the field. */
    public static function saysNothing(?string $text): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', (string) $text) !== 1;
    }
}
