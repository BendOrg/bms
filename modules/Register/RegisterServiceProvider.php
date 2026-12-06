<?php

namespace Modules\Register;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Modules\Register\Access\RegisterAbilities;
use Modules\Register\Console\Leavers;
use Throwable;

class RegisterServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RegisterAbilities::register();

        $this->app->make(SettingRegistry::class)->define(
            new SettingDefinition(
                key: 'wh.roles_owing',
                module: 'register',
                label: 'Roles that owe work hours',
                kind: 'text',
                help: 'People who live on a lot in one of these roles owe work hours. Comma list of: owner, tenant, family, visitor, house_sitter, other.',
            ),
            new SettingDefinition(
                key: 'core.former_resident_months',
                module: 'core',
                label: 'Months a former resident can still sign in',
                kind: 'number',
                help: 'When someone stops owning, living on a lot or caring for someone who does, their log-in becomes Former resident. This many whole months after their last day here it is switched off.',
                check: self::checked(Leavers::months(...)),
            ),
            new SettingDefinition(
                key: 'core.levels_not_leaving',
                module: 'core',
                label: 'Log-in levels that never count as having left',
                kind: 'text',
                help: 'Log-ins at these levels belong to people from outside Bend by the nature of the job, and are never made former residents. Comma list of level names, for example auditor,bookkeeper. Leave empty for none.',
                check: self::checked(Leavers::levels(...)),
            ),
        );

        if ($this->app->runningInConsole()) {
            $this->commands([Leavers::class]);
        }

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'register');

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }

    /** A setting check from a parser that throws on a bad value. */
    private static function checked(\Closure $parse): \Closure
    {
        return function (string $value) use ($parse): ?string {
            try {
                $parse($value);

                return null;
            } catch (Throwable $e) {
                return $e->getMessage();
            }
        };
    }
}
