<?php

namespace Modules\Core\Support;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The date and time at Bend, in one place (#150). Code that needs "today" for a business rule (who lives
 * where now, which period runs, when a removal may finish) asks here instead of working it out itself.
 *
 * The answers use Bend's own time zone, whatever the app's is. The rest of the site still assumes the two are
 * the same, though: timestamps are stored and shown in the app's time zone and the nightly jobs run on its
 * clock. So the Core service provider calls checkAppTimezone() at boot, and a server set to another zone
 * stops with a clear message instead of disagreeing with itself between midnight and mid-morning.
 */
final class BendDate
{
    public const TIMEZONE = 'Australia/Sydney';

    /** The moment now, at Bend. */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE);
    }

    /** The start of today, at Bend. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today(self::TIMEZONE);
    }

    /** Today at Bend as Y-m-d, the form the date columns hold. */
    public static function todayString(): string
    {
        return self::today()->toDateString();
    }

    /** The start of the given day (Y-m-d) at Bend. */
    public static function startOf(string $ymd): CarbonImmutable
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $ymd, self::TIMEZONE);
        if ($day === null) {
            throw new RuntimeException("'{$ymd}' is not a date in the form Y-m-d.");
        }

        return $day;
    }

    /**
     * The day given as a real Y-m-d date, or the fallback for anything else: a form's date that may be missing or
     * half typed, read to fill a list before the form is checked (#417).
     */
    public static function dayOr(mixed $given, CarbonImmutable $fallback): CarbonImmutable
    {
        if (! is_string($given) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $given) !== 1) {
            return $fallback;
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $given, self::TIMEZONE);

        return $day !== null && $day->format('Y-m-d') === $given ? $day : $fallback;
    }

    /** The moment at Bend, to show or to read its day: a stored timestamp, say. */
    public static function local(\DateTimeInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::instance($moment)->setTimezone(self::TIMEZONE);
    }

    /** The day (Y-m-d) a moment falls on at Bend. */
    public static function dayOf(\DateTimeInterface $moment): string
    {
        return self::local($moment)->toDateString();
    }

    /** Stops when the app's time zone is not Bend's. */
    public static function checkAppTimezone(mixed $appTimezone): void
    {
        if ($appTimezone !== self::TIMEZONE) {
            throw new RuntimeException('The app time zone is '.var_export($appTimezone, true).', but BMS works in '
                .self::TIMEZONE.'. Set APP_TIMEZONE='.self::TIMEZONE.' in .env (and run `php artisan optimize` on a server).');
        }
    }
}
