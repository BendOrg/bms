<?php

namespace Modules\WorkHours\Entries;

/** How hours and dollars are written for people to read, in one place (#207). */
final class Hours
{
    /** Hours with up to two decimals and no trailing zeros: 2, 2.5, 2.25. */
    public static function format(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** Dollars with cents and thousands separators: $1,234.50. */
    public static function money(float $value): string
    {
        return '$'.number_format($value, 2);
    }
}
