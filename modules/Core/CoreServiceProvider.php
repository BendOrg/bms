<?php

namespace Modules\Core;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Access\Abilities;

/**
 * Template for every module's service provider: copy it, change the name.
 */
class CoreServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Abilities::register();

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'core');

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
