<?php

namespace Modules\Register;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Modules\Register\Access\RegisterAbilities;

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
        );

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'register');

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }
}
