<?php

namespace Modules\Core;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Access\Abilities;
use Modules\Core\Console\Backup;
use Modules\Core\Console\CheckAuditTrail;
use Modules\Core\Settings\SettingRegistry;

/**
 * Template for every module's service provider: copy it, change the name.
 */
class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SettingRegistry::class);
    }

    public function boot(): void
    {
        Abilities::register();

        if ($this->app->runningInConsole()) {
            $this->commands([CheckAuditTrail::class, Backup::class]);
        }

        // Coarse per-IP cap on log-in posts, so rotating emails cannot grow the audit trail without bound.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'core');

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }
}
