<?php

namespace Modules\Core;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Access\Abilities;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\Access;
use Modules\Core\Console\Backup;
use Modules\Core\Console\CheckAuditTrail;
use Modules\Core\Console\FirstLogin;
use Modules\Core\Console\LiftIpBlock;
use Modules\Core\Http\Middleware\ModuleOn;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\SettingRegistry;

/**
 * Template for every module's service provider: copy it, change the name.
 */
class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AbilityRegistry::class);
        $this->app->singleton(Access::class);
        $this->app->singleton(PolicyRegistry::class);
        $this->app->singleton(SettingRegistry::class);
        $this->app->singleton(ModuleRegistry::class);
    }

    public function boot(): void
    {
        Abilities::register();

        $this->app->make(PolicyRegistry::class)->declare(
            new PolicyDefinition('bms-application', 'core', 'BMS Application Policy'),
        );

        // A switched-off module refuses its own abilities; everything else is left to the other gates.
        Gate::before(function (?Authenticatable $user, string $ability) {
            foreach (app(ModuleRegistry::class)->all() as $module) {
                if (in_array($ability, $module->abilities, true) && ! app(ModuleRegistry::class)->isOn($module->key)) {
                    return false;
                }
            }

            return null;
        });
        Blade::if('module', fn (string $key) => app(ModuleRegistry::class)->isOn($key));
        Route::aliasMiddleware('module', ModuleOn::class);

        // Text people type (task names, notes) goes into markdown mails: escape it so it cannot add links or images.
        Markdown::withSecuredEncoding();

        if ($this->app->runningInConsole()) {
            $this->commands([CheckAuditTrail::class, Backup::class, FirstLogin::class, LiftIpBlock::class]);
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
