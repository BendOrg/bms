<?php

namespace Modules\Register;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Contacts\CarerLinks;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Modules\Register\Access\RegisterAbilities;
use Modules\Register\Console\Leavers;
use Modules\Register\Contacts\RegisterCarerLinks;
use Modules\Register\Database\Factories\CarerStates;
use Modules\Register\Http\Controllers\StayController;
use Modules\Register\Privacy\RegisterPersonalData;
use Modules\Register\Register\GroupMemberships;
use Modules\Register\Register\MoveInChecks;
use Throwable;

class RegisterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Core asks who looks after whom; the register's carer links answer.
        $this->app->singleton(CarerLinks::class, RegisterCarerLinks::class);
        // What other modules need before someone moves in; they add their checks in their providers.
        $this->app->singleton(MoveInChecks::class);
    }

    public function boot(): void
    {
        // What Register adds to Core's contact: its group memberships, and the factory's carer states.
        Contact::resolveRelationUsing('memberships', GroupMemberships::relation(...));
        // The factories are development-only (autoload-dev); a release has neither them nor ContactFactory (#240).
        if (class_exists(CarerStates::class)) {
            CarerStates::register();
        }

        RegisterAbilities::register($this->app->make(AbilityRegistry::class));
        $this->app->make(PersonalDataRegistry::class)->add(new RegisterPersonalData);

        $this->app->make(SettingRegistry::class)->define(
            new SettingDefinition(
                key: 'core.leaving_user_months',
                module: 'core',
                policy: 'bms-application',
                label: 'Months a leaving user can still sign in',
                kind: 'number',
                help: 'When someone stops owning, living on a lot or caring for someone who does, their log-in becomes a leaving user. This many whole months after their last day here it is switched off.',
                check: self::checked(Leavers::months(...)),
            ),
            new SettingDefinition(
                key: 'core.groups_not_leaving',
                module: 'core',
                policy: 'bms-application',
                label: 'Access groups whose members never count as having left',
                kind: 'text',
                help: 'Members of these access groups belong to people from outside Bend by the nature of the job, and are never made leaving users. Comma list of access-group keys, for example auditors,bookkeepers. Leave empty for none.',
                check: self::checked(Leavers::groups(...)),
            ),
            new SettingDefinition(
                key: Leavers::GRACE,
                module: 'core',
                policy: 'bms-application',
                label: 'Days of grace before someone counts as having left',
                kind: 'number',
                help: 'Someone whose last day owning, living on a lot or caring for someone who does has passed keeps their log-in and groups for this many more days, so a move within Bend entered in two steps, or a move-out recorded by mistake, can be put right first. 0 for none.',
                check: self::checked(Leavers::graceDays(...)),
            ),
            new SettingDefinition(
                key: StayController::SETTING,
                module: 'register',
                policy: 'bms-application',
                label: 'Months ahead a resident may record their own stay',
                kind: 'number',
                help: 'On My details a resident can record that they are visiting or house-sitting at another house, until about a date. That date may be at most this many whole months ahead. A longer stay goes to the Admin Team.',
                check: self::checked(StayController::maxMonths(...)),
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
