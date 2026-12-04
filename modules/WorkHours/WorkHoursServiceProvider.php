<?php

namespace Modules\WorkHours;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Settings\SettingRegistry;
use Modules\WorkHours\Settings\WorkHoursSettings;

class WorkHoursServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(SettingRegistry::class)->define(...WorkHoursSettings::definitions());

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'workhours');

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }
}
