<?php

namespace Modules\WorkHours\Settings;

use Closure;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingDefinition;

/**
 * The dated policy settings the work-hours module reads. They hold no values:
 * the values are dated lines the Treasurer adds under Policy settings.
 */
final class WorkHoursSettings
{
    /**
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        $m = 'workhours';

        return [
            new SettingDefinition('wh.period_months', $m, 'Months in a work-hours period', 'number',
                help: 'Whole months. Must fit the period starts evenly: 6 months with starts 1,7.',
                check: self::periodMonthsCheck()),
            new SettingDefinition('wh.period_starts', $m, 'Months a period starts in', 'months',
                help: 'Comma list of months, evenly spaced round the year, for example 1,7.',
                check: self::periodStartsCheck()),
            new SettingDefinition('wh.hours_per_period', $m, 'Hours owed per adult each period', 'number'),
            new SettingDefinition('wh.hours_per_vacant_lot_period', $m, 'Hours owed per vacant lot each period', 'number'),
            new SettingDefinition('wh.rate_per_hour', $m, 'Dollars per hour not worked', 'money'),
            new SettingDefinition('wh.adult_age', $m, 'Age at which hours are owed', 'number'),
            new SettingDefinition('wh.exempt_from_age', $m, 'Age from which hours are no longer owed', 'number',
                help: 'Leave empty for no upper age.'),
            new SettingDefinition('wh.cutoff_days', $m, 'Days after a period ends that it stays open', 'number',
                help: 'Leave empty to keep the previous period open.'),
            new SettingDefinition('wh.max_hours_per_day', $m, 'Most hours that can be recorded for one person in a day', 'number'),
            new SettingDefinition('wh.carry_over', $m, 'Whose extra hours carry over', 'choice',
                choices: ['none', 'vacant_nonresident', 'everyone']),
            new SettingDefinition('wh.household_offset', $m, 'Hours worked offset others in the household', 'yesno'),
            new SettingDefinition('wh.bill_to', $m, 'Who receives the bill', 'choice',
                choices: ['lot_owner', 'person']),
            new SettingDefinition('wh.org_billing', $m, 'How work for organisations is billed', 'choice',
                choices: ['all_hours', 'shortfall', 'residents', 'none']),
            new SettingDefinition('wh.org_rate', $m, 'Dollars per hour billed to an organisation', 'money',
                help: 'Leave empty to use the normal rate.'),
            new SettingDefinition('wh.org_passon', $m, 'What is passed on to the worker for organisation work', 'choice',
                choices: ['worked', 'received', 'none']),
            new SettingDefinition('wh.org_passon_to', $m, 'Who organisation pass-on goes to', 'text'),
            new SettingDefinition('wh.billing_on', $m, 'Bills for hours not worked are switched on', 'yesno'),
            new SettingDefinition('wh.board_nudge', $m, 'Remind the board about open claims', 'yesno'),
            new SettingDefinition('wh.board_flag_over_percent', $m, 'Flag a board claim this many percent over its estimate', 'number'),
        ];
    }

    /**
     * @return Closure(string, string): ?string
     */
    private static function periodStartsCheck(): Closure
    {
        return function (string $value, string $effectiveFrom): ?string {
            $starts = self::parseStarts($value);
            $spacing = $starts === null ? null : self::spacing($starts);
            if ($spacing === null) {
                return 'Period starts must be evenly spaced round the year, for example 1,7 or 1,4,7,10.';
            }
            if (! self::startsAPeriod($effectiveFrom, $starts)) {
                return 'A period setting must start on the first day of a period: the first of one of these months.';
            }
            $length = self::otherNumber('wh.period_months', $effectiveFrom);
            if ($length !== null && $length !== $spacing) {
                return "Those starts make periods of {$spacing} months, but the period length in force from {$effectiveFrom} is {$length}.";
            }

            return null;
        };
    }

    /**
     * @return Closure(string, string): ?string
     */
    private static function periodMonthsCheck(): Closure
    {
        return function (string $value, string $effectiveFrom): ?string {
            if (! ctype_digit(trim($value)) || (int) $value < 1 || (int) $value > 12) {
                return 'Give the period length as a whole number of months from 1 to 12.';
            }
            $length = (int) $value;
            $starts = self::otherStarts($effectiveFrom);
            if ($starts === null) {
                return null;
            }
            $spacing = self::spacing($starts);
            if ($spacing !== $length) {
                return "A period of {$length} months does not fit the period starts in force from {$effectiveFrom} (".implode(',', $starts).').';
            }
            if (! self::startsAPeriod($effectiveFrom, $starts)) {
                return 'A period setting must start on the first day of a period: the first of one of the months '.implode(',', $starts).'.';
            }

            return null;
        };
    }

    /**
     * @return list<int>|null sorted, or null when not a list of distinct months
     */
    private static function parseStarts(string $value): ?array
    {
        $months = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            if (! ctype_digit($part) || (int) $part < 1 || (int) $part > 12) {
                return null;
            }
            $months[] = (int) $part;
        }
        if (count(array_unique($months)) !== count($months)) {
            return null;
        }
        sort($months);

        return $months;
    }

    /**
     * The months between starts when they are evenly spaced round the year, else null.
     *
     * @param  list<int>  $starts  sorted
     */
    private static function spacing(array $starts): ?int
    {
        $count = count($starts);
        if ($count === 0 || 12 % $count !== 0) {
            return null;
        }
        $n = intdiv(12, $count);
        foreach ($starts as $i => $month) {
            $next = $starts[($i + 1) % $count];
            if ((($next - $month + 12 - 1) % 12) + 1 !== $n) {
                return null;
            }
        }

        return $n;
    }

    /**
     * @param  list<int>  $starts
     */
    private static function startsAPeriod(string $date, array $starts): bool
    {
        return (bool) preg_match('/^\d{4}-(\d{2})-01$/', $date, $match) && in_array((int) $match[1], $starts, true);
    }

    private static function otherNumber(string $key, string $on): ?int
    {
        $raw = self::other($key, $on);

        return $raw !== null && ctype_digit($raw) ? (int) $raw : null;
    }

    /**
     * @return list<int>|null
     */
    private static function otherStarts(string $on): ?array
    {
        $raw = self::other('wh.period_starts', $on);

        return $raw === null ? null : self::parseStarts($raw);
    }

    private static function other(string $key, string $on): ?string
    {
        try {
            $raw = trim(app(PolicySettings::class)->get($key, $on));
        } catch (MissingPolicySetting) {
            return null;
        }

        return $raw === '' ? null : $raw;
    }
}
