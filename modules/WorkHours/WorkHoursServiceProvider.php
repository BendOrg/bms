<?php

namespace Modules\WorkHours;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\View;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\LeavingUserPages;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Console\NightlyJobs;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleServiceProvider;
use Modules\Core\Pages\Checklist;
use Modules\Core\Pages\Menu;
use Modules\Core\Pages\MenuItem;
use Modules\Core\Pages\PageSlots;
use Modules\Core\Pages\StopPages;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Privacy\PersonalData;
use Modules\Core\Settings\PolicySettings;
use Modules\Groups\Api\GroupWithdrawalChecks;
use Modules\Register\Api\MoveInChecks;
use Modules\WorkHours\Access\WorkHoursAbilities;
use Modules\WorkHours\Console\ConvertOldImport;
use Modules\WorkHours\Console\MintPeriods;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Groups\GroupPages;
use Modules\WorkHours\Import\WorkHoursImporter;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\OwnCurrency;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\RequestMemo;
use Modules\WorkHours\Pages\HomeLines;
use Modules\WorkHours\Pages\JobRowComposer;
use Modules\WorkHours\Pages\TaskRowComposer;
use Modules\WorkHours\Privacy\WorkHoursPersonalData;
use Modules\WorkHours\Register\RegisterPages;
use Modules\WorkHours\Seeders\WorkHoursSeeder;
use Modules\WorkHours\Settings\WorkHoursSettings;

class WorkHoursServiceProvider extends ModuleServiceProvider
{
    public const KEY = 'workhours';

    protected function definition(): ModuleDefinition
    {
        return new ModuleDefinition(
            key: self::KEY,
            name: 'Work hours',
            description: 'Recording hours, hours owed, reports and the job board',
            owns: [
                'Recording hours and withdrawing entries',
                'Hours owed, periods, exemptions and carry-over',
                'The period overview, the shortfall list and possible doubles',
                'Paper sheets',
                'Projects, tasks and the job board',
                'The wh. policy settings',
                'Task emails and the nightly work-hours jobs',
            ],
            code: 'wh',
        );
    }

    protected function registerModule(): void
    {
        // One window per request: the gate asks it once per entry row, and it reads the settings once per day asked about.
        $this->app->scoped(RecordingWindow::class, fn ($app) => RecordingWindow::fromSettings($app->make(PolicySettings::class), $app->make(PeriodCalendar::class)));
        // Scoped like the PolicySettings it reads through: one per request or job.
        $this->app->scoped(PeriodCalendar::class);
        // The periods and their rules, read once a request (#208).
        $this->app->scoped(RequestMemo::class);
    }

    protected function abilities(AbilityRegistry $abilities): void
    {
        WorkHoursAbilities::register($abilities);
        // Which starter groups hold work hours' abilities when a new BMS makes them (StarterGroups).
        $abilities->starterTicks([
            'record-for-others' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN],
            'manage-any-group-tasks' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'manage-wh-member-tasks' => StarterGroups::TAKING_PART,
            'view-wh-periods' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN, StarterGroups::AUDITORS],
            'view-wh-households' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'keep-doubles' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN],
            'view-wh-billing' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'bill-wh-periods' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS],
            'manage-wh-org-deals' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS],
            'view-wh-lot-hours' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN, StarterGroups::AUDITORS],
            'view-wh-reports' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN, StarterGroups::CONVENORS, StarterGroups::RESIDENTS, StarterGroups::AUDITORS],
            'manage-exemptions' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'view-exemptions' => [StarterGroups::FINANCE, StarterGroups::ADMIN, StarterGroups::AUDITORS],
            'manage-paper-sheets' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN],
            'withdraw-any-entry' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'move-wh-entries' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'record-own-hours' => StarterGroups::TAKING_PART,
            'add-task' => StarterGroups::TAKING_PART,
            'use-board' => StarterGroups::TAKING_PART,
            'view-any-board-photo' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS],
            'review-tasks' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
        ]);
    }

    protected function policies(): array
    {
        return [new PolicyDefinition('work-contributions', self::KEY, 'Work Contributions Policy', draftCheck: WorkHoursSettings::draftCheck())];
    }

    protected function settings(): array
    {
        return WorkHoursSettings::definitions();
    }

    /** The made-up values a test site's seeded first version holds (PolicySeeding). */
    protected function demoValues(): array
    {
        return [
            'wh.period_months' => '6', 'wh.period_starts' => '1,7',
            'wh.hours_per_period' => '24', 'wh.hours_per_vacant_lot_period' => '24', 'wh.vacant_lot_owners_owing' => 'one', 'wh.rate_per_hour' => '25',
            'wh.roles_owing' => 'owner,tenant,family',
            'wh.cutoff_days' => '', 'wh.max_hours_per_day' => '16', 'wh.paper_sheet_log_days' => '7', 'wh.carry_over' => 'vacant_nonresident',
            'wh.household_offset' => 'no', 'wh.bill_to' => 'lot_owner', 'wh.org_billing' => 'shortfall',
            'wh.org_rate' => '', 'wh.org_passon' => 'none', 'wh.org_passon_to' => 'BENCH',
            'wh.billing_on' => 'yes',
            'wh.alt_currency_name' => 'Sapphs',
        ];
    }

    protected function personalData(): PersonalData
    {
        return new WorkHoursPersonalData;
    }

    protected function demoSeeder(): string
    {
        return WorkHoursSeeder::class;
    }

    protected function oldBmsImporter(): ?string
    {
        return WorkHoursImporter::class;
    }

    protected function consoleCommands(): array
    {
        return [MintPeriods::class, ConvertOldImport::class];
    }

    protected function schedule(Schedule $schedule): void
    {
        NightlyJobs::add($schedule, self::KEY, 'wh:mint-periods', '00:15');
    }

    protected function bootModule(): void
    {
        // Work hours' parts of the register's pages, its check before a move-in, and before a group is withdrawn.
        RegisterPages::register($this->app->make(PageSlots::class), $this->app->make(MoveInChecks::class), $this->app->make(GroupWithdrawalChecks::class), $this->app->make(OwnCurrency::class));
        // A group's open projects on the group's own page (#417).
        GroupPages::register($this->app->make(PageSlots::class));
        // Its tiles, the viewer's hours and the jobs waiting for their roles on the home page (#396).
        $this->app->make(HomeLines::class)->register($this->app->make(PageSlots::class), $this->app->make(Checklist::class));
        // What a task row may offer is worked out here, not in the view (#220).
        View::composer('workhours::tasks._row', TaskRowComposer::class);
        View::composer('workhours::tasks._job', JobRowComposer::class);

        $menu = $this->app->make(Menu::class);
        $menu->fold(self::KEY, 'Work hours', 50);
        $menu->add(self::KEY,
            new MenuItem(self::KEY, 'My hours', 'wh.my-hours', pattern: 'wh.*', order: 10),
            // The same two pages as My hours' tiles, for those who take part in work hours (#417).
            new MenuItem(self::KEY, 'Task lists', 'wh.tasks.index', 'record-own-hours', pattern: 'wh.tasks.*', order: 12),
            new MenuItem(self::KEY, 'Job board', 'wh.board.index', 'use-board', pattern: 'wh.board.*', order: 14),
            new MenuItem(self::KEY, 'Hours periods', 'wh.periods.current', 'view-wh-periods', pattern: 'wh.periods.*', order: 20),
            new MenuItem(self::KEY, 'Billing', 'wh.billing.current', 'view-wh-billing', pattern: 'wh.periods.billing', order: 25),
            // Every resident may hold this one: it names nobody (#468).
            new MenuItem(self::KEY, 'Period overview', 'wh.reports.current', 'view-wh-reports', pattern: 'wh.periods.summary', order: 16),
            new MenuItem(self::KEY, 'Exemptions', 'wh.exemptions.index', 'view-exemptions', pattern: 'wh.exemptions.*', order: 40),
            new MenuItem(self::KEY, 'Paper sheets', 'wh.paper.index', 'manage-paper-sheets', pattern: 'wh.paper.*', order: 50),
        );

        // A leaving user still sees their own hours.
        $this->app->make(LeavingUserPages::class)->allow('GET', 'work-hours');
        $this->app->make(StopPages::class)->add(NoPeriodBefore::class, 'There is no work-hours period yet');
    }
}
