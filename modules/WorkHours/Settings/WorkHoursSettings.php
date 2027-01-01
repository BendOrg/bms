<?php

namespace Modules\WorkHours\Settings;

use Closure;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Settings\SettingDefinition;
use Modules\WorkHours\Obligations\BillTo;
use Modules\WorkHours\Obligations\CarryOverRule;
use Modules\WorkHours\Obligations\LatestPeriodStart;
use Modules\WorkHours\Obligations\OrgBilling;
use Modules\WorkHours\Obligations\OrgPassOn;
use Modules\WorkHours\Obligations\VacantLotOwners;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * The settings of the Work Contributions Policy that the work-hours module reads. They hold no values:
 * the values sit in the versions of the policy, entered under Policies.
 */
final class WorkHoursSettings
{
    /**
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        $m = WorkHoursServiceProvider::KEY;

        return [
            new SettingDefinition('wh.period_months', $m, 'Months in a work-hours period', 'number',
                policy: 'work-contributions',
                help: 'A whole number of months that divides 12, starting on the first day of a period. It must match the period starts: for example 6 months with starts 1,7.'),
            new SettingDefinition('wh.period_starts', $m, 'Months a period starts in', 'months',
                policy: 'work-contributions',
                help: 'Comma list of the months in which a period begins, evenly spaced round the year, for example 1,7 for January and July.'),
            new SettingDefinition('wh.hours_per_period', $m, 'Hours owed per person each period', 'number',
                policy: 'work-contributions',
                help: 'Hours each person in an owing role owes for a whole period. Someone who lives here for part of a period owes a share by days.'),
            new SettingDefinition('wh.hours_per_vacant_lot_period', $m, 'Hours owed per vacant lot each period', 'number',
                policy: 'work-contributions',
                help: 'Hours the owner of a lot owes for a whole period in which nobody who owes hours lives on it. Part of a period counts by days.'),
            new SettingDefinition('wh.vacant_lot_owners_owing', $m, 'Owners who owe hours for an empty lot', 'choice',
                choices: array_column(VacantLotOwners::cases(), 'value'),
                policy: 'work-contributions',
                help: 'When a lot with more than one owner stands empty. one: only the owner ticked "receives invoice" owes the vacant-lot hours. each: every owner owes them. A lot owned by an organisation follows wh.org_billing instead.'),
            new SettingDefinition('wh.rate_per_hour', $m, 'Dollars per hour not worked', 'money',
                policy: 'work-contributions',
                help: 'What one hour not worked costs on the bill. A change applies from the next period that starts on or after its date.'),
            new SettingDefinition('wh.roles_owing', $m, 'Roles that owe work hours', 'text',
                policy: 'work-contributions',
                help: 'People who live on a lot in one of these roles owe work hours. Comma list of: owner, tenant, family, visitor, house_sitter, other.'),
            new SettingDefinition('wh.cutoff_days', $m, 'Days after a period ends that it stays open', 'number',
                policy: 'work-contributions',
                help: 'How many days after a period ends people can still record hours in it. After that the earliest date that can be recorded is the start of the current period. Leave empty to keep the previous period open.'),
            new SettingDefinition('wh.max_hours_per_day', $m, 'Most hours that can be recorded for one person in a day', 'number',
                policy: 'work-contributions',
                help: 'Entries that would take one person\'s day over this are refused: online entries, lines from a paper sheet and job board claims.'),
            new SettingDefinition('wh.paper_sheet_log_days', $m, 'Most days between a paper sheet being handed in and being logged', 'number',
                policy: 'work-contributions',
                help: 'A whole number of days. An officer can log a paper sheet only if it was handed in at most this many days before today; an older sheet is refused. For example 7: a sheet handed in last Monday can still be logged on Monday this week.'),
            new SettingDefinition('wh.carry_over', $m, 'Whose extra hours carry over', 'choice',
                choices: array_column(CarryOverRule::cases(), 'value'),
                policy: 'work-contributions',
                help: 'Who may count an entry in the period before or after the one it was worked in. none: nobody. vacant_nonresident: owners of a lot that stands empty for part of the period and who do not live on it. everyone: anyone.'),
            new SettingDefinition('wh.household_offset', $m, 'Hours worked offset others in the household', 'yesno',
                policy: 'work-contributions',
                help: 'yes: one adult\'s extra hours cover another adult\'s shortfall in the same household. no: each adult\'s hours count only for themselves.'),
            new SettingDefinition('wh.bill_to', $m, 'Who receives the bill', 'choice',
                choices: array_column(BillTo::cases(), 'value'),
                policy: 'work-contributions',
                help: 'lot_owner: the lot owner ticked "receives invoice" gets the bill for everyone on the lot, tenants included. person: each person is billed for their own shortfall. household: the resident ticked "receives household bills" gets the bill for everyone in their household; hours owed for an empty lot still go to the lot owner.'),
            new SettingDefinition('wh.org_billing', $m, 'How work for organisations is billed', 'choice',
                choices: array_column(OrgBilling::cases(), 'value'),
                policy: 'work-contributions',
                help: 'For a lot owned by an organisation. all_hours: all mandatory hours will be billed worked and un-worked, to an organisation with the work hours deal on its contact page; one without pays only for hours not worked. shortfall: the organisation pays only for the hours its residents did not work. residents: each resident is billed for their own hours not worked. none: nothing is billed. For example, with 24 hours per period, 2 households of one adult each and 30 hours worked: all_hours bills 48 hours, shortfall bills 18.'),
            new SettingDefinition('wh.org_rate', $m, 'Dollars per hour billed to an organisation', 'money',
                policy: 'work-contributions',
                help: 'The rate used when an organisation pays for hours on its lot. Leave empty to use the normal rate per hour.'),
            new SettingDefinition('wh.org_passon', $m, 'What is passed on to the worker for organisation work', 'choice',
                choices: array_column(OrgPassOn::cases(), 'value'),
                policy: 'work-contributions',
                help: 'The amount shown as to be passed on for an organisation lot, to whoever the next setting names. worked: the value of the hours its residents worked, for an organisation that pays for all hours; if it has a work hours deal, a household\'s extra hours count for its other households that fell short. received: everything the organisation was billed. none: nothing.'),
            new SettingDefinition('wh.org_passon_to', $m, 'Who organisation pass-on goes to', 'text',
                policy: 'work-contributions',
                help: 'The name the pass-on amount for organisation work is shown as going to, for example BENCH.'),
            new SettingDefinition('wh.alt_currency_name', $m, 'Name of the alternative currency', 'text',
                policy: 'work-contributions',
                help: 'The name of the currency other than Australian dollars that a lot owner may choose to pay their work-hour bill in, for example Sapphs. Each owner\'s choice is recorded on the lot page, from a date.'),
            new SettingDefinition('wh.billing_on', $m, 'Bills for hours not worked are switched on', 'yesno',
                policy: 'work-contributions',
                help: 'yes: the overview shows amounts and the shortfall list is there to enter bills in MYOB. no: hours are still counted, but no amounts or shortfall list are shown.'),
            new SettingDefinition('wh.member_tasks_approved', $m, 'Tasks added by group members are approved as added', 'yesno',
                policy: 'work-contributions',
                help: 'yes: a task added by a member of the group is approved as it is added. no: only a task added by one of the group\'s convenors is; a member\'s task waits for another member to approve it. Hours count from the start either way.'),
        ];
    }

    /**
     * The checks that need several settings or the history, run on a whole draft of the Work Contributions Policy.
     *
     * @return Closure(array<string, string>, string, ?PolicyVersion, bool, ?PolicyVersion): ?string
     */
    public static function draftCheck(): Closure
    {
        return function (array $values, string $inEffectFrom, ?PolicyVersion $inForce, bool $isFirst, ?PolicyVersion $next = null): ?string {
            $months = trim((string) ($values['wh.period_months'] ?? ''));
            $starts = self::parseStarts((string) ($values['wh.period_starts'] ?? ''));

            if (! ctype_digit($months) || (int) $months < 1 || 12 % (int) $months !== 0) {
                return 'Give the period length as a whole number of months that divides the year: 1, 2, 3, 4, 6 or 12.';
            }
            if ($starts === null || self::spacing($starts) !== (int) $months) {
                return 'The period starts must be distinct months, evenly spaced by the period length: 6 months with 1,7; 3 months with 1,4,7,10; 12 months with 1.';
            }

            // Bend would hand out the value of hours it was never paid for (#449).
            if (trim((string) ($values['wh.org_billing'] ?? '')) === OrgBilling::Shortfall->value && trim((string) ($values['wh.org_passon'] ?? '')) === OrgPassOn::Worked->value) {
                return 'An organisation that pays only for hours not worked brings in nothing for the hours worked, so those cannot be passed on. Bill organisations for all hours, or pass on "received" or "none".';
            }

            // A stored period keeps the version it was minted with, so a version may only start after the latest one.
            $latest = app(LatestPeriodStart::class)();
            if ($latest !== null && $inEffectFrom <= $latest) {
                return "A period starting on {$latest} already uses the version in force then. Choose a start date after {$latest}.";
            }

            if ($inForce !== null) {
                $oldMonths = trim((string) ($inForce->values()['wh.period_months'] ?? ''));
                $oldStarts = self::parseStarts((string) ($inForce->values()['wh.period_starts'] ?? ''));
                $changed = $oldMonths !== $months || $oldStarts !== $starts;
                if ($changed && $oldStarts !== null) {
                    if (! self::startsAPeriod($inEffectFrom, $starts) || ! self::startsAPeriod($inEffectFrom, $oldStarts)) {
                        return 'A change of the period pattern must take effect on the first day of a period under both the old and the new pattern.';
                    }
                }
            }

            if ($next !== null) {
                $nextStarts = self::parseStarts((string) ($next->values()['wh.period_starts'] ?? ''));
                $nextMonths = trim((string) ($next->values()['wh.period_months'] ?? ''));
                $nextFrom = $next->in_effect_from->toDateString();
                if ($nextStarts !== null && ($nextMonths !== $months || $nextStarts !== $starts)
                    && (! self::startsAPeriod($nextFrom, $starts) || ! self::startsAPeriod($nextFrom, $nextStarts))) {
                    return "Version {$next->number} takes effect on {$nextFrom} with a different period pattern. That date must be the first day of a period under both patterns, and it is not under this draft's.";
                }
            }

            if ($isFirst && ! self::startsAPeriod($inEffectFrom, $starts)) {
                return 'The first version of the Work Contributions Policy must take effect on the first day of a period: the first of one of the start months.';
            }

            return null;
        };
    }

    /**
     * The start months, sorted, or null when one is not a month or a month repeats.
     *
     * @return list<int>|null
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
}
