<?php

namespace Modules\WorkHours\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Seeder;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Import\ImportReport;
use Modules\Core\Import\OldBmsData;
use Modules\Core\Pages\Format;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Core\Seeders\SeedGuard;
use Modules\Core\Values\Money;
use Modules\WorkHours\Obligations\Period;
use RuntimeException;
use Throwable;

/**
 * For a local trial run of the old-BMS import, and for a review on staging with the real data (#430): leaves only what the import needs. The admin (the only
 * contact, a system admin, named in IMPORT_ADMIN_*), the residents access group (on staging every starter group), and version 1 of every
 * settings policy, in effect from the first day of the earliest old work period, with Bend's own rules where
 * the made-up values differ (BEND_RULES). The Work Contributions Policy gets a later version where the old BMS's
 * rate per hour changed. It lives in Work hours because it names Work hours settings; Core
 * may not.
 */
class ImportPreparationSeeder extends Seeder
{
    /**
     * Bend's rules, where the made-up values of PolicySeeding differ: extra hours never carry over to another
     * period, one adult's extra hours cover another's shortfall in the same household, and an organisation pays
     * for every household's hours, the worked ones being passed on, as it has since the old BMS began (#448, #449).
     */
    private const BEND_RULES = ['wh.carry_over' => 'none', 'wh.household_offset' => 'yes', 'wh.org_billing' => 'all_hours', 'wh.org_passon' => 'worked'];

    // The registry comes through the constructor, so run() takes no argument, as every seeder's does
    // (SeederGuardTest calls run() on each one; db:seed builds the seeder through the container).
    public function __construct(private readonly PolicyRegistry $policies, private readonly Application $app) {}

    public function run(): void
    {
        SeedGuard::refuseProduction();

        $email = self::config('import_admin_email', 'IMPORT_ADMIN_EMAIL');
        $first = self::config('import_admin_first_name', 'IMPORT_ADMIN_FIRST_NAME');
        $last = self::config('import_admin_last_name', 'IMPORT_ADMIN_LAST_NAME');
        $password = CoreSeeder::seedPassword();
        $from = $this->earliestStart();

        CoreSeeder::makeUser($first, $last, $email, LoginKind::SystemAdmin, $password);
        if ($this->app->environment('staging')) {
            StarterGroups::ensureAll(); // The reviewers need the officers' groups to be put in (#430).
        } else {
            StarterGroups::ensure(StarterGroups::RESIDENTS);
        }

        foreach (array_keys($this->policies->all()) as $policyKey) {
            $values = PolicySeeding::values($policyKey);
            foreach (self::BEND_RULES as $key => $value) {
                if (array_key_exists($key, $values)) {
                    $values[$key] = $value;
                }
            }
            if (! array_key_exists('wh.rate_per_hour', $values)) {
                PolicySeeding::acceptOnce($policyKey, $values, $from);

                continue;
            }
            foreach ($this->workContributions($values, $from) as $day => $version) {
                $day === $from ? PolicySeeding::acceptOnce($policyKey, $version, $day) : PolicySeeding::acceptNext($policyKey, $version, $day);
            }
        }
    }

    /**
     * The versions of the Work Contributions Policy: a new one from each period in which the old BMS's rate per hour
     * changed (#449). Worked out from the files and the period settings, not through PeriodCalendar: asking that
     * stores the period, with the version then in force.
     *
     * @param  array<string, string>  $values
     * @return array<string, array<string, string>> the values by the day they take effect, the first on $from
     */
    private function workContributions(array $values, string $from): array
    {
        $old = [];
        foreach ((new OldBmsData(storage_path('app/private/import')))->rows('work_periods') as $row) {
            $start = substr(trim((string) ($row['d_start'] ?? '')), 0, 10);
            $end = substr(trim((string) ($row['d_end'] ?? '')), 0, 10);
            $rate = self::rate($row['sapphs_per_hour'] ?? null);
            if ($start !== '' && $end !== '' && $rate !== null) {
                $old[] = ['start' => $start, 'end' => $end, 'rate' => $rate];
            }
        }

        $starts = array_map(intval(...), explode(',', $values['wh.period_starts']));
        $versions = [];
        $day = $from;
        do {
            foreach ($old as $o) {
                if ($o['start'] <= $day && $o['end'] >= $day) {
                    $values['wh.rate_per_hour'] = $o['rate'];
                }
            }
            if ($versions === [] || $versions[array_key_last($versions)] !== $values) {
                $versions[$day] = $values;
            }
            $day = Period::containing(CarbonImmutable::parse($day), (int) $values['wh.period_months'], $starts)->end->addDay()->toDateString();
        } while ($old !== [] && $day <= max(array_column($old, 'end')));

        return $versions;
    }

    /** The old BMS's rate per hour, in Sapphs, which it also billed in dollars: "20.00" as "20". Null when it has none. */
    private static function rate(?string $value): ?string
    {
        $value = trim((string) $value);

        return is_numeric($value) && (float) $value > 0 ? Format::number(Money::fromFloat((float) $value)) : null;
    }

    private static function config(string $key, string $env): string
    {
        $value = trim((string) config("bms.{$key}"));
        if ($value === '') {
            throw new RuntimeException("Refusing to prepare the import: {$env} is empty. Set it in .env.");
        }

        return $value;
    }

    /** The date of the earliest d_start in work_periods.csv. */
    private function earliestStart(): string
    {
        $folder = storage_path('app/private/import');
        $data = new OldBmsData($folder);
        $report = new ImportReport;
        if (! $data->require('work_periods', ['d_start'], $report)) {
            throw new RuntimeException('Refusing to prepare the import: '.implode(' ', $report->problems())." (looked in {$folder})");
        }

        $dates = [];
        foreach ($data->rows('work_periods') as $row) {
            $value = trim((string) ($row['d_start'] ?? ''));
            if ($value === '') {
                continue;
            }
            try {
                $dates[] = CarbonImmutable::parse(substr($value, 0, 10))->toDateString();
            } catch (Throwable) {
                throw new RuntimeException("Refusing to prepare the import: work_periods.csv has a d_start that is not a date: {$value}.");
            }
        }
        if ($dates === []) {
            throw new RuntimeException('Refusing to prepare the import: work_periods.csv has no d_start.');
        }
        sort($dates);

        return $dates[0];
    }
}
