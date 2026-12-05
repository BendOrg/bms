<?php

namespace Modules\WorkHours;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingRegistry;
use Modules\WorkHours\Access\WorkHoursAbilities;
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

        $this->app->make(SettingRegistry::class)->define(...WorkHoursSettings::definitions());

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'workhours');

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }
}
