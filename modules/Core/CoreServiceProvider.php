<?php

namespace Modules\Core;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Access\Abilities;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\Access;
use Modules\Core\Console\Backup;
use Modules\Core\Console\CheckAuditTrail;
use Modules\Core\Console\CheckConfig;
use Modules\Core\Console\FinishRemovals;
use Modules\Core\Console\FirstLogin;
use Modules\Core\Console\LiftIpBlock;
use Modules\Core\Console\MakeSystemAdmin;
use Modules\Core\Console\ResetTwoStepCommand;
use Modules\Core\Contacts\CarerLinks;
use Modules\Core\Contacts\NoCarerLinks;
use Modules\Core\Http\Middleware\ModuleOn;
use Modules\Core\Http\Middleware\SecurityHeaders;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Pages\PageSlots;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Privacy\CorePersonalData;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Security\IpGuard;
use Modules\Core\Security\SecurityConfig;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Modules\Core\TwoStep\TwoStepRule;

/**
 * Template for every module's service provider: copy it, change the name.
 */
class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AbilityRegistry::class);
        $this->app->singleton(Access::class);
        $this->app->singleton(TwoStepRule::class);
        $this->app->singleton(PolicyRegistry::class);
        $this->app->singleton(SettingRegistry::class);
        $this->app->singleton(ModuleRegistry::class);
        $this->app->singleton(PersonalDataRegistry::class);
        // One per request or job: it remembers the versions it has read (#172).
        $this->app->scoped(PolicySettings::class);
        $this->app->singleton(PageSlots::class);
        // Nobody looks after anybody until a module that keeps carer links binds its own (Register does).
        $this->app->singletonIf(CarerLinks::class, NoCarerLinks::class);
    }

    public function boot(): void
    {
        $this->protectProductionDatabase();

        Abilities::register($this->app->make(AbilityRegistry::class));
        // A version read inside a transaction that then rolled back may never have been saved.
        Event::listen(TransactionRolledBack::class, fn () => PolicySettings::forget());
        $this->app->make(PersonalDataRegistry::class)->add(new CorePersonalData);

        $this->app->make(PolicyRegistry::class)->declare(
            new PolicyDefinition('bms-application', 'core', 'BMS Application Policy'),
        );
        $this->app->make(SettingRegistry::class)->define(
            new SettingDefinition(
                key: 'core.roll_keep_years',
                module: 'core',
                policy: 'bms-application',
                label: "Years to keep a person's roll data after they leave the NA Roll",
                kind: 'number',
                blank: 'roll data waits',
                help: 'When someone on the NA Roll asks for their data to be removed, their name, email and address stay this many years after they leave the roll. Leave empty until Bend has checked what the Act requires: roll data then waits.',
                // Checked when the draft is saved, so the nightly job never meets a value it cannot read.
                check: fn (string $value): ?string => $value === '' || (preg_match('/^\d{1,3}$/', $value) === 1 && (int) $value >= 1 && (int) $value <= 100)
                    ? null : 'Give a whole number of years from 1 to 100, or leave it empty.',
            ),
        );

        // The one central check. A switched-off module refuses its abilities and object rules to everyone;
        // an object rule then runs its own Gate::define, for system admins too; a tickable ability is
        // granted to a system admin, else to whoever is in a current group that has it ticked.
        Gate::before(function (?Authenticatable $user, string $ability) {
            $definition = app(AbilityRegistry::class)->get($ability);
            if ($definition === null) {
                return null;
            }
            if (! app(ModuleRegistry::class)->isOn($definition->module)) {
                return false;
            }
            if ($definition->objectRule) {
                return null;
            }
            if (! $user instanceof Contact) {
                return false;
            }

            return $user->isSystemAdmin() || in_array($ability, app(Access::class)->abilitiesOf($user), true);
        });
        Blade::if('module', fn (string $key) => app(ModuleRegistry::class)->isOn($key));
        // @pageSlot('slot.name', [context]): what the switched-on modules add to the page here (PageSlots).
        Blade::directive('pageSlot', fn (string $expression) => '<?php echo app(\\'.PageSlots::class.'::class)->render('.$expression.'); ?>');
        Route::aliasMiddleware('module', ModuleOn::class);
        // First in the web group, so every page the group answers carries the headers (#234). Through the
        // HTTP kernel, not the router: the kernel copies its own groups over the router's when it is built.
        $this->app->make(HttpKernel::class)->prependMiddlewareToGroup('web', SecurityHeaders::class);

        // Text people type (task names, notes) goes into markdown mails: escape it so it cannot add links or images.
        Markdown::withSecuredEncoding();

        if ($this->app->runningInConsole()) {
            $this->commands([CheckAuditTrail::class, CheckConfig::class, Backup::class, FinishRemovals::class, FirstLogin::class, LiftIpBlock::class, MakeSystemAdmin::class, ResetTwoStepCommand::class]);
        }

        // Coarse per-address cap on log-in posts, so rotating emails cannot grow the audit trail without bound.
        // Counted per IP guard subject, so a whole IPv6 /64 shares one cap (#156).
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(SecurityConfig::int('login_posts_per_minute'))->by(IpGuard::subject((string) $request->ip())));

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'core');

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }

    /**
     * On production, migrate:fresh, migrate:refresh, migrate:reset, migrate:rollback and db:wipe refuse
     * to run, --force or not: they would drop the audit trail and the roll (#167).
     */
    public function protectProductionDatabase(): void
    {
        DB::prohibitDestructiveCommands($this->app->isProduction());
    }
}
