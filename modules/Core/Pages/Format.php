<?php

namespace Modules\Core\Pages;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Modules\Core\Support\BendDate;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;

/**
 * How dates, hours and money are written for people to read, in one place (#226). Views use the Blade
 * directives (@date, @dateLong, @dayMonth, @weekdayDayMonth, @datetime, @hours, @number, @money); PHP code calls
 * these methods. A null value gives null, which a view prints as nothing and `?? 'text'` can replace. Hours and
 * money may be given as the Hours and Money value objects (#206) or as plain numbers.
 */
final class Format
{
    /**
     * A date in a table or list: 3 Mar 2027.
     *
     * @return ($value is null ? null : string)
     */
    /** A day; $none stands in for no date (an open end: "now"). */
    public static function date(?CarbonInterface $value, ?string $none = null): ?string
    {
        return $value?->format('j M Y') ?? $none;
    }

    public static function dateLong(?CarbonInterface $value, ?string $none = null): ?string
    {
        return $value?->format('j F Y') ?? $none;
    }

    /** A day within the year in view, without the year: 3 March. */
    public static function dayMonth(?CarbonInterface $value): ?string
    {
        return $value?->format('j F');
    }

    /** A day with its weekday, without the year, as a page heading gives today: Wednesday 3 March. */
    public static function weekdayDayMonth(?CarbonInterface $value): ?string
    {
        return $value?->format('l j F');
    }

    /** The day of a moment (a timestamp), as it is in Bend. */
    public static function localDate(?\DateTimeInterface $value): ?string
    {
        return $value === null ? null : self::date(BendDate::local($value));
    }

    public static function localDateLong(?\DateTimeInterface $value): ?string
    {
        return $value === null ? null : self::dateLong(BendDate::local($value));
    }

    public static function dateTime(?CarbonInterface $value): ?string
    {
        return $value?->timezone(BendDate::TIMEZONE)->format('j M Y, g:i a');
    }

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

    /**
     * Hours rounded to the whole hour the commercial way, a half going up (away from zero): 284.75 is "285",
     * 2.5 is "3", 2.49 is "2". For the GM report, read across a room (#415).
     *
     * @return ($value is null ? null : string)
     */
    public static function wholeHours(Hours|float|null $value): ?string
    {
        return $value === null ? null : (string) (int) round(self::float($value), 0, PHP_ROUND_HALF_UP);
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
