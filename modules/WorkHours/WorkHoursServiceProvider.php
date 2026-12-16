<?php

namespace Modules\WorkHours;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\LeavingUserPages;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Console\NightlyJobs;
use Modules\Core\Modules\DemoSeeders;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Pages\Menu;
use Modules\Core\Pages\MenuItem;
use Modules\Core\Pages\PageSlots;
use Modules\Core\Pages\StopPages;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingRegistry;
use Modules\Register\Register\MoveInChecks;
use Modules\WorkHours\Access\WorkHoursAbilities;
use Modules\WorkHours\Console\MintPeriods;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\RequestMemo;
use Modules\WorkHours\Privacy\WorkHoursPersonalData;
use Modules\WorkHours\Register\RegisterPages;
use Modules\WorkHours\Seeders\WorkHoursSeeder;
use Modules\WorkHours\Settings\WorkHoursSettings;

class WorkHoursServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One window per request: the gate asks it once per entry row, and it reads the settings once per day asked about.
        $this->app->scoped(RecordingWindow::class, fn ($app) => RecordingWindow::fromSettings($app->make(PolicySettings::class), $app->make(PeriodCalendar::class)));
        // Scoped like the PolicySettings it reads through: one per request or job.
        $this->app->scoped(PeriodCalendar::class);
        // The periods and their rules, read once a request (#208).
        $this->app->scoped(RequestMemo::class);
    }

    public function boot(): void
    {
        $abilities = $this->app->make(AbilityRegistry::class);
        WorkHoursAbilities::register($abilities);
        // Which starter groups hold work hours' abilities when a new BMS makes them (StarterGroups).
        $abilities->starterTicks([
            'record-for-others' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN],
            'manage-any-group-tasks' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'manage-convened-group-tasks' => StarterGroups::TAKING_PART,
            'view-wh-periods' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::AUDITORS],
            'keep-doubles' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS],
            'bill-wh-periods' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS],
            'view-wh-reports' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN, StarterGroups::AUDITORS],
            'manage-exemptions' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'view-exemptions' => [StarterGroups::FINANCE, StarterGroups::ADMIN, StarterGroups::AUDITORS],
            'manage-paper-sheets' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN],
            'withdraw-any-entry' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'record-own-hours' => StarterGroups::TAKING_PART,
            'add-task' => StarterGroups::TAKING_PART,
            'use-board' => StarterGroups::TAKING_PART,
            'check-convenor-board-jobs' => [StarterGroups::BOOKKEEPERS],
            'view-any-board-photo' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS],
            'review-tasks' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'receive-task-review-emails' => [StarterGroups::ADMIN],
        ]);
        $this->app->make(PersonalDataRegistry::class)->add(new WorkHoursPersonalData);
        // Work hours' parts of the register's pages, and its check before a move-in.
        RegisterPages::register($this->app->make(PageSlots::class), $this->app->make(MoveInChecks::class));

        $this->app->make(ModuleRegistry::class)->define(new ModuleDefinition(
            key: 'workhours',
            name: 'Work hours',
            description: 'Recording hours, hours owed, reports and the job board',
            owns: [
                'Recording hours and withdrawing entries',
                'Hours owed, periods, exemptions and carry-over',
                'GM reports, the shortfall list and possible doubles',
                'Paper sheets',
                'Projects, tasks and the job board',
                'The wh. policy settings',
                'Task emails and the nightly work-hours jobs',
            ],
            code: 'wh',
        ));

        $this->app->make(PolicyRegistry::class)->declare(
            new PolicyDefinition('work-contributions', 'workhours', 'Work Contributions Policy', draftCheck: WorkHoursSettings::draftCheck()),
        );

        $settings = $this->app->make(SettingRegistry::class);
        $settings->define(...WorkHoursSettings::definitions());
        // The made-up values a test site's seeded first version holds (PolicySeeding).
        $settings->demoValues([
            'wh.period_months' => '6', 'wh.period_starts' => '1,7',
            'wh.hours_per_period' => '24', 'wh.hours_per_vacant_lot_period' => '24', 'wh.vacant_lot_owners_owing' => 'one', 'wh.rate_per_hour' => '25',
            'wh.roles_owing' => 'owner,tenant,family',
            'wh.cutoff_days' => '', 'wh.max_hours_per_day' => '16', 'wh.carry_over' => 'vacant_nonresident',
            'wh.household_offset' => 'no', 'wh.bill_to' => 'lot_owner', 'wh.org_billing' => 'all_hours',
            'wh.org_rate' => '', 'wh.org_passon' => 'worked', 'wh.org_passon_to' => 'BENCH',
            'wh.billing_on' => 'yes',
            'wh.alt_currency_name' => 'Sapphs',
        ]);
        $this->app->make(DemoSeeders::class)->add(WorkHoursSeeder::class);

        $menu = $this->app->make(Menu::class);
        $menu->fold('workhours', 'Work hours', 50);
        $menu->add('workhours',
            new MenuItem('workhours', 'My hours', 'wh.my-hours', pattern: 'wh.*', order: 10),
            new MenuItem('workhours', 'Hours periods', 'wh.periods.current', 'view-wh-periods', pattern: 'wh.periods.*', order: 20),
            new MenuItem('workhours', 'GM reports', 'wh.reports.current', 'view-wh-reports', pattern: 'wh.periods.summary', order: 30),
            new MenuItem('workhours', 'Exemptions', 'wh.exemptions.index', 'view-exemptions', pattern: 'wh.exemptions.*', order: 40),
            new MenuItem('workhours', 'Paper sheets', 'wh.paper.index', 'manage-paper-sheets', pattern: 'wh.paper.*', order: 50),
        );

        // A leaving user still sees their own hours.
        $this->app->make(LeavingUserPages::class)->allow('GET', 'work-hours');
        $this->app->make(StopPages::class)->add(NoPeriodBefore::class, 'There is no work-hours period yet');
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => NightlyJobs::add($schedule, 'workhours', 'wh:mint-periods', '00:15'));

        if ($this->app->runningInConsole()) {
            $this->commands([MintPeriods::class]);
        }

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'workhours');

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }
}
