<?php

namespace Modules\WorkHours\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Seeder;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Import\ImportReport;
use Modules\Core\Import\OldBmsData;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Core\Seeders\SeedGuard;
use RuntimeException;
use Throwable;

/**
 * For a local trial run of the old-BMS import, and for a review on staging with the real data (#430): leaves only what the import needs. The admin (the only
 * contact, a system admin, named in IMPORT_ADMIN_*), the residents access group (on staging every starter group), and version 1 of every
 * settings policy, in effect from the first day of the earliest old work period, with Bend's own rules where
 * the made-up values differ (BEND_RULES). It lives in Work hours because it names Work hours settings; Core
 * may not.
 */
class ImportPreparationSeeder extends Seeder
{
    /**
     * Bend's rules, where the made-up values of PolicySeeding differ: extra hours never carry over to another
     * period, one adult's extra hours cover another's shortfall in the same household, and an organisation
     * pays for every household's hours, worked or not (#448).
     */
    private const BEND_RULES = ['wh.carry_over' => 'none', 'wh.household_offset' => 'yes', 'wh.org_billing' => 'all_hours'];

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
            PolicySeeding::acceptOnce($policyKey, $values, $from);
        }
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
