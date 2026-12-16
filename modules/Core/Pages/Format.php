<?php

namespace Modules\Core\Pages;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Modules\Core\Support\BendDate;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;

/**
 * How dates, hours and money are written for people to read, in one place (#226). Views use the Blade
 * directives (@date, @dateLong, @datetime, @hours, @number, @money); PHP code calls these methods.
 * A null value gives null, which a view prints as nothing and `?? 'text'` can replace. Hours and money may be
 * given as the Hours and Money value objects (#206) or as plain numbers.
 */
final class Format
{
    /**
     * A date in a table or list: 3 Mar 2027.
     *
     * @return ($value is null ? null : string)
     */
    public static function date(?CarbonInterface $value): ?string
    {
        return $value?->format('j M Y');
    }

    /**
     * A date in a sentence: 3 March 2027.
     *
     * @return ($value is null ? null : string)
     */
    public static function dateLong(?CarbonInterface $value): ?string
    {
        return $value?->format('j F Y');
    }

    /**
     * A moment, in the site's time zone: 3 Mar 2027, 2:15 pm.
     *
     * @return ($value is null ? null : string)
     */
    public static function dateTime(?CarbonInterface $value): ?string
    {
        return $value?->timezone(BendDate::TIMEZONE)->format('j M Y, g:i a');
    }

    /**
     * A number with up to two decimals and no trailing zeros or separators: 2, 2.5, 2.25, 1234.5.
     *
     * @return ($value is null ? null : string)
     */
    public static function number(Hours|Money|float|null $value): ?string
    {
        return $value === null ? null : rtrim(rtrim(number_format(self::float($value), 2, '.', ''), '0'), '.');
    }

    /**
     * Hours, written as a number: 2, 2.5, 2.25.
     *
     * @return ($value is null ? null : string)
     */
    public static function hours(Hours|float|null $value): ?string
    {
        return self::number($value);
    }

    /** A number and its word, the word plural unless the number is 1: "1 hour", "2.5 hours". */
    public static function count(Hours|float $value, string $word): string
    {
        $number = self::number($value);

        return $number.' '.($number === '1' ? $word : Str::plural($word));
    }

    /**
     * Dollars with cents and thousands separators: $1,234.50.
     *
     * @return ($value is null ? null : string)
     */
    public static function money(Money|float|null $value): ?string
    {
        return $value === null ? null : '$'.number_format(self::float($value), 2);
    }

    private static function float(Hours|Money|float $value): float
    {
        return match (true) {
            $value instanceof Hours, $value instanceof Money => $value->toFloat(),
            default => $value,
        };
    }
}
