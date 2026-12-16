<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Log;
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
        // attribute that is not fillable throws, so tests catch them (#151). Staging, where people try the
        // pages out, logs them instead, so a lazy load the tests missed is found without the page failing.
        Model::shouldBeStrict(! $this->app->isProduction());
        if ($this->app->environment('staging')) {
            Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
                Log::warning('Lazy load of '.$relation.' on '.$model::class);
            });
            Model::handleMissingAttributeViolationUsing(function (Model $model, string $key): mixed {
                Log::warning('Missing attribute '.$key.' on '.$model::class);

                return null;
            });
            Model::handleDiscardedAttributeViolationUsing(function (Model $model, array $keys): void {
                Log::warning('Discarded attributes '.implode(', ', $keys).' on '.$model::class);
            });
        }
    }
}
