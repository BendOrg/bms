<?php

namespace Modules\WorkHours;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingRegistry;
use Modules\WorkHours\Access\WorkHoursAbilities;
use Modules\WorkHours\Console\MintPeriods;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Settings\WorkHoursSettings;

class WorkHoursServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One window per request: the gate asks it once per entry row, and it reads the settings once per day asked about.
        $this->app->scoped(RecordingWindow::class, fn ($app) => RecordingWindow::fromSettings($app->make(PolicySettings::class)));
    }

    public function boot(): void
    {
        WorkHoursAbilities::register();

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
            abilities: [
                'record-for-others', 'manage-group-tasks', 'view-wh-periods', 'keep-doubles', 'view-wh-reports',
                'manage-exemptions', 'view-exemptions', 'manage-paper-sheets', 'withdraw-any-entry', 'withdraw-entry',
                'check-board-job', 'withdraw-board-job', 'view-board-photo',
            ],
            menu: [
                ['label' => 'My hours', 'href' => '/work-hours', 'ability' => null, 'pattern' => 'work-hours*'],
                ['label' => 'Hours periods', 'href' => '/work-hours/periods', 'ability' => 'view-wh-periods', 'pattern' => null],
                ['label' => 'GM reports', 'href' => '/work-hours/reports', 'ability' => 'view-wh-reports', 'pattern' => 'work-hours/periods/*/summary'],
                ['label' => 'Exemptions', 'href' => '/work-hours/exemptions', 'ability' => 'view-exemptions', 'pattern' => null],
                ['label' => 'Paper sheets', 'href' => '/work-hours/paper', 'ability' => 'manage-paper-sheets', 'pattern' => null],
            ],
        ));

        $this->app->make(PolicyRegistry::class)->declare(
            new PolicyDefinition('work-contributions', 'workhours', 'Work Contributions Policy', draftCheck: WorkHoursSettings::draftCheck()),
        );

        $this->app->make(SettingRegistry::class)->define(...WorkHoursSettings::definitions());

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
