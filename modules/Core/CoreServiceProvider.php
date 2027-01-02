<?php

namespace Modules\Core;

use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\Access;
use Modules\Core\Access\CoreAbilities;
use Modules\Core\Access\LeavingUserPages;
use Modules\Core\Access\ViewingAs;
use Modules\Core\Console\Backup;
use Modules\Core\Console\CheckAuditTrail;
use Modules\Core\Console\CheckConfig;
use Modules\Core\Console\FinishRemovals;
use Modules\Core\Console\FirstLogin;
use Modules\Core\Console\ImportOldBms;
use Modules\Core\Console\LiftIpBlock;
use Modules\Core\Console\MakeModule;
use Modules\Core\Console\MakeSystemAdmin;
use Modules\Core\Console\NightlyJobs;
use Modules\Core\Console\ResetTwoStepCommand;
use Modules\Core\Console\UnheldAbilities;
use Modules\Core\Contacts\CarerLinks;
use Modules\Core\Contacts\NoCarerLinks;
use Modules\Core\Http\Controllers\CspReportController;
use Modules\Core\Http\Middleware\EndOldSessions;
use Modules\Core\Http\Middleware\EnsureActive;
use Modules\Core\Http\Middleware\LeavingUserLimits;
use Modules\Core\Http\Middleware\ModuleOn;
use Modules\Core\Http\Middleware\RequireTwoStep;
use Modules\Core\Http\Middleware\SecurityHeaders;
use Modules\Core\Import\OldBmsImporters;
use Modules\Core\Import\PeopleImporter;
use Modules\Core\Mail\StagingMail;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;
use Modules\Core\Modules\DemoSeeders;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Modules\ModuleServiceProvider;
use Modules\Core\Modules\ModuleStates;
use Modules\Core\Pages\BendCalendar;
use Modules\Core\Pages\Checklist;
use Modules\Core\Pages\Format;
use Modules\Core\Pages\HomeComposer;
use Modules\Core\Pages\HomeLines;
use Modules\Core\Pages\LayoutComposer;
use Modules\Core\Pages\Menu;
use Modules\Core\Pages\MenuItem;
use Modules\Core\Pages\NotAllowedComposer;
use Modules\Core\Pages\OwnPageComposer;
use Modules\Core\Pages\PageSlots;
use Modules\Core\Pages\PersonPages;
use Modules\Core\Pages\StopPages;
use Modules\Core\Pages\TwoStepComposer;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Privacy\CorePersonalData;
use Modules\Core\Privacy\PersonalData;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Security\IpGuard;
use Modules\Core\Security\SecurityConfig;
use Modules\Core\Security\Turnstile;
use Modules\Core\Security\TurnstileNotConfigured;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Modules\Core\Support\BendDate;
use Modules\Core\TwoStep\TwoStepRule;
use Throwable;

/**
 * Core's provider: the shared registries every module fills, the central gate, the web middleware, the Blade
 * directives and Core's own pages. A module's provider does not copy this one: it extends ModuleServiceProvider
 * as this one does (docs/adding-a-module.md; bms:make-module writes one).
 */
class CoreServiceProvider extends ModuleServiceProvider
{
    public const KEY = 'core';

    protected function definition(): ModuleDefinition
    {
        return new ModuleDefinition(
            key: self::KEY,
            name: 'Core',
            description: 'Log-ins, access groups, settings, audit trail',
            owns: [],
            switchable: false,
        );
    }

    protected function registerModule(): void
    {
        $this->app->singleton(AbilityRegistry::class);
        // One per request or job: it remembers each contact's abilities (#147).
        $this->app->scoped(Access::class);
        $this->app->scoped(ViewingAs::class);
        // Scoped, as the Access it holds.
        $this->app->scoped(TwoStepRule::class);
        $this->app->singleton(PolicyRegistry::class);
        $this->app->singleton(SettingRegistry::class);
        // The module definitions are made once; their switch states are read once per request or job (#147).
        $this->app->singleton(ModuleRegistry::class);
        $this->app->scoped(ModuleStates::class);
        $this->app->singleton(PersonalDataRegistry::class);
        // One per request or job: it remembers the versions it has read (#172).
        $this->app->scoped(PolicySettings::class);
        $this->app->singleton(PageSlots::class);
        $this->app->singleton(Checklist::class);
        $this->app->singleton(Menu::class);
        $this->app->singleton(StopPages::class);
        $this->app->singleton(PersonPages::class);
        $this->app->singleton(LeavingUserPages::class);
        $this->app->singleton(DemoSeeders::class);
        $this->app->singleton(OldBmsImporters::class);
        // Nobody looks after anybody until a module that keeps carer links binds its own (Register does).
        $this->app->singletonIf(CarerLinks::class, NoCarerLinks::class);
    }

    protected function oldBmsImporter(): ?string
    {
        return PeopleImporter::class;
    }

    protected function abilities(AbilityRegistry $abilities): void
    {
        CoreAbilities::register($abilities);
    }

    protected function policies(): array
    {
        return [new PolicyDefinition('bms-application', self::KEY, 'BMS Application Policy')];
    }

    protected function settings(): array
    {
        return [
            new SettingDefinition(
                key: 'core.roll_keep_years',
                module: self::KEY,
                policy: 'bms-application',
                label: "Years to keep a person's roll data after they leave the NA Roll",
                kind: 'number',
                blank: 'roll data waits',
                help: 'When someone on the NA Roll asks for their data to be removed, their name, email and address stay this many years after they leave the roll. Leave empty until Bend has checked what the Act requires: roll data then waits.',
                // Checked when the draft is saved, so the nightly job never meets a value it cannot read.
                check: fn (string $value): ?string => $value === '' || (preg_match('/^\d{1,3}$/', $value) === 1 && (int) $value >= 1 && (int) $value <= 100)
                    ? null : 'Give a whole number of years from 1 to 100, or leave it empty.',
            ),
        ];
    }

    protected function demoValues(): array
    {
        return ['core.roll_keep_years' => '7'];
    }

    protected function personalData(): PersonalData
    {
        return new CorePersonalData;
    }

    protected function consoleCommands(): array
    {
        return [CheckAuditTrail::class, CheckConfig::class, Backup::class, FinishRemovals::class, FirstLogin::class, ImportOldBms::class, LiftIpBlock::class, MakeModule::class, MakeSystemAdmin::class, ResetTwoStepCommand::class, UnheldAbilities::class];
    }

    protected function schedule(Schedule $schedule): void
    {
        NightlyJobs::add($schedule, self::KEY, 'queue:prune-failed --hours='.config('bms.failed_jobs_keep_hours'), '00:45');
        NightlyJobs::add($schedule, self::KEY, 'core:finish-removals', '01:30');
        // Checks the whole chain, so the audit page, which checks only the entries since, rests on a recent
        // check of every entry (#168). How often is not a rule of the organisation, so it is in config.
        NightlyJobs::add($schedule, self::KEY, 'bms:audit-check --record-only', (string) config('bms.audit_check_at'));
        NightlyJobs::add($schedule, self::KEY, 'bms:backup', '04:30');
        // Sends the queued mails (the forgot mail, the work-hours mails) every minute. It mails nobody on
        // failure: a mail it cannot send stays in failed_jobs.
        $schedule->command('queue:work --stop-when-empty --tries=1 --max-time=50')->everyMinute()->withoutOverlapping(5);
    }

    protected function bootModule(): void
    {
        // Every "today" in BMS is Bend's (#150); a server in another time zone stops here.
        BendDate::checkAppTimezone(config('app.timezone'));

        $this->protectProductionDatabase();

        // Staging mails its listed reviewers only, whatever sends the mail (#430).
        Event::listen(MessageSending::class, StagingMail::class);

        // A version read inside a transaction that then rolled back may never have been saved.
        Event::listen(TransactionRolledBack::class, fn () => PolicySettings::forget());
        // Each log-in starts its session's absolute count (#154).
        Event::listen(Login::class, function () {
            $this->app->make(ViewingAs::class)->stop();
            if (request()->hasSession()) {
                request()->session()->put(EndOldSessions::STARTED, now()->getTimestamp());
            }
        });

        // The one central check. A switched-off module refuses its abilities and object rules to everyone;
        // an object rule then runs its own Gate::define, for system admins too; a tickable ability is
        // granted to a system admin, else to whoever is in a current group that has it ticked.
        Gate::before(function (?Authenticatable $user, string $ability) {
            $definition = $this->app->make(AbilityRegistry::class)->get($ability);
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

            // A system admin viewing BMS as a group has that group's ticks and nothing more (#469).
            $viewed = $this->app->make(ViewingAs::class)->group($user);
            if ($viewed !== null) {
                return in_array($ability, $this->app->make(Access::class)->abilitiesOfGroup($viewed), true);
            }

            return $user->isSystemAdmin() || in_array($ability, app(Access::class)->abilitiesOf($user), true);
        });
        // The layout's and the two-step partials' facts come from view composers, not from the views (#220).
        View::composer('layouts.app', LayoutComposer::class);
        View::composer('errors::403', NotAllowedComposer::class);
        View::composer('home', HomeComposer::class);
        HomeLines::register($this->app->make(PageSlots::class));
        View::composer('core::two-step._status', TwoStepComposer::class.'@status');
        View::composer('core::two-step._my-details', TwoStepComposer::class.'@mine');
        View::composer(['core::two-step.codes', 'core::two-step.setup', 'core::me.email', 'core::me.email-confirm'], OwnPageComposer::class);
        View::composer('core::auth.turnstile', fn ($view) => $view->with('turnstileField', Turnstile::FIELD));
        Blade::if('module', fn (string $key) => app(ModuleRegistry::class)->isOn($key));
        // @pageSlot('slot.name', [context]): what the switched-on modules add to the page here (PageSlots).
        Blade::directive('pageSlot', fn (string $expression) => '<?php echo app(\\'.PageSlots::class.'::class)->render('.$expression.'); ?>');
        // @date, @dateLong, @dayMonth, @weekdayDayMonth, @localDate, @localDateLong, @datetime, @hours, @number, @count, @money: the house formats
        // (#226), see Format. @date($to, 'now') writes "now" for no date; @localDate($moment) the day of a timestamp in Bend.
        foreach (['date' => 'date', 'dateLong' => 'dateLong', 'dayMonth' => 'dayMonth', 'weekdayDayMonth' => 'weekdayDayMonth', 'localDate' => 'localDate', 'localDateLong' => 'localDateLong', 'datetime' => 'dateTime', 'hours' => 'hours', 'wholeHours' => 'wholeHours', 'number' => 'number', 'count' => 'count', 'money' => 'money'] as $directive => $method) {
            Blade::directive($directive, fn (string $expression) => '<?php echo e(\\'.Format::class.'::'.$method.'('.$expression.')); ?>');
        }
        Route::aliasMiddleware('module', ModuleOn::class);
        // Through the HTTP kernel, not the router: the kernel copies its own groups over the router's when it
        // is built. First in the web group, so every page the group answers carries the headers (#234); the
        // others after Laravel's own, in this order, and after them those of the modules (Register's welcome).
        $kernel = $this->app->make(HttpKernel::class);
        $kernel->prependMiddlewareToGroup('web', SecurityHeaders::class);
        $kernel->appendMiddlewareToGroup('web', EnsureActive::class);
        $kernel->appendMiddlewareToGroup('web', EndOldSessions::class);
        $kernel->appendMiddlewareToGroup('web', RequireTwoStep::class);
        $kernel->appendMiddlewareToGroup('web', LeavingUserLimits::class);

        // Exceptions that stop a page with a message (a module adds its own to StopPages), rendered one way.
        $stops = $this->app->make(StopPages::class);
        $stops->add(MissingPolicySetting::class, 'A policy setting is missing', policyHint: true);
        $stops->add(TurnstileNotConfigured::class, 'Log-in is switched off');
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler) {
            if ($handler instanceof Handler) {
                $handler->renderable(fn (Throwable $e) => app(StopPages::class)->render($e));
            }
        });

        // What a leaving user may still reach of Core's: the home page, logging in and out, setting a
        // password, and their own log-in email and two-step log-in. Modules add theirs.
        $leaving = $this->app->make(LeavingUserPages::class);
        $leaving->allow('GET', '/', 'login', 'login/two-step', 'password/set/{token}', 'me/email', 'me/email/{token}', 'me/two-step', 'me/two-step/codes');
        $leaving->allow('POST', 'login', 'login/two-step', 'logout', 'password/set', 'me/email', 'me/email/{token}', 'me/two-step', 'me/two-step/codes');

        $this->menu($this->app->make(Menu::class));

        // Text people type (task names, notes) goes into markdown mails: escape it so it cannot add links or images.
        Markdown::withSecuredEncoding();

        // Coarse per-address cap on log-in posts, so rotating emails cannot grow the audit trail without bound.
        // Counted per IP guard subject, so a whole IPv6 /64 shares one cap (#156).
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(SecurityConfig::int('login_posts_per_minute'))->by(IpGuard::subject((string) $request->ip())));

        // Content security policy reports (#234): outside the web group, so no session, cookie or CSRF token.
        RateLimiter::for('csp-report', fn (Request $request) => Limit::perMinute(SecurityConfig::int('csp_reports_per_minute'))->by(IpGuard::subject((string) $request->ip())));
        if (! $this->app->routesAreCached()) {
            Route::post('/csp-report', CspReportController::class)->middleware('throttle:csp-report')->name('core.csp-report');
        }
    }

    /** The Calendar, and the Admin fold-out with Core's pages in it, and their badge. Modules add their own entries. */
    private function menu(Menu $menu): void
    {
        // No ability: the calendar is for everyone who can log in. Without its address there is nothing to open.
        $menu->add(null, new MenuItem(self::KEY, 'Calendar', fn (): ?string => BendCalendar::url() === null ? null : route('core.calendar', [], false), pattern: 'core.calendar', order: 47));
        $menu->fold('admin', 'Admin', 100);
        $menu->add('admin',
            new MenuItem(self::KEY, 'Policies', 'core.policies.index', 'see-policies', pattern: 'core.policies.*', order: 10),
            new MenuItem(self::KEY, 'Audit trail', 'core.audit.index', 'view-audit', order: 20),
            new MenuItem(self::KEY, 'Modules', 'core.modules.index', 'view-modules', pattern: 'core.modules.*', order: 30),
            // While an address is blocked, the count also shows as a badge on the closed Admin fold-out, so officers notice it (#78).
            new MenuItem(self::KEY, 'Blocked addresses', 'core.ip-blocks.index', 'manage-ip-blocks', pattern: 'core.ip-blocks.*', order: 40,
                count: fn () => IpBlock::query()->inForce()->count(),
                countLabel: fn (int $n) => $n.' blocked '.Str::plural('address', $n)),
            new MenuItem(self::KEY, 'Removals', 'core.removals.index', 'view-removals', pattern: ['core.removals.index', 'core.removals.prepare', 'core.removals.confirm', 'core.removals.bills-settled', 'core.removals.withdraw'], order: 60),
            new MenuItem(self::KEY, 'Access groups', 'core.access-groups.index', 'view-access-groups', pattern: 'core.access-groups.*', order: 70),
        );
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
