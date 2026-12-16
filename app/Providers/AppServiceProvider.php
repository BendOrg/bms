<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Page links in the app's look, not the framework's (#227).
        Paginator::defaultView('pagination.default');
        Paginator::defaultSimpleView('pagination.simple');

        // Outside production a lazy load, an attribute that was never selected, or a mass-assigned
        // attribute that is not fillable throws, so tests and staging catch them (#151).
        Model::shouldBeStrict(! $this->app->isProduction());
    }
}
