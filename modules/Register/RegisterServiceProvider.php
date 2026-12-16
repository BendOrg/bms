<?php

namespace Modules\Register;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\LeavingUserPages;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Console\NightlyJobs;
use Modules\Core\Contacts\CarerLinks;
use Modules\Core\Events\ContactWithdrawn;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\DemoSeeders;
use Modules\Core\Pages\Menu;
use Modules\Core\Pages\MenuItem;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Modules\Register\Access\RegisterAbilities;
use Modules\Register\Console\Leavers;
use Modules\Register\Contacts\LeaveGroupsOnWithdrawal;
use Modules\Register\Contacts\RegisterCarerLinks;
use Modules\Register\Database\Factories\CarerStates;
use Modules\Register\Http\Controllers\StayController;
use Modules\Register\Http\Middleware\WelcomeFirst;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Pages\LoginPanelComposer;
use Modules\Register\Privacy\RegisterPersonalData;
use Modules\Register\Register\GroupMemberships;
use Modules\Register\Register\MoveInChecks;
use Modules\Register\Register\WhoLivesWhere;
use Modules\Register\Seeders\RegisterSeeder;
use Throwable;

class RegisterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The register's technical settings, read as config('register.<key>') (#148).
        $this->mergeConfigFrom(__DIR__.'/config/register.php', 'register');
        // Core asks who looks after whom; the register's carer links answer.
        $this->app->singleton(CarerLinks::class, RegisterCarerLinks::class);
        // What other modules need before someone moves in; they add their checks in their providers.
        $this->app->singleton(MoveInChecks::class);
    }

    public function boot(): void
    {
        // What Register adds to Core's contact: its group memberships, and the factory's carer states.
        Contact::resolveRelationUsing('memberships', GroupMemberships::relation(...));
        // A contact withdrawn in Core leaves Bend's groups (domain events: docs/current-state.md).
        Event::listen(ContactWithdrawn::class, LeaveGroupsOnWithdrawal::class);
        // The factories are development-only (autoload-dev); a release has neither them nor ContactFactory (#240).
        if (class_exists(CarerStates::class)) {
            CarerStates::register();
        }

        $abilities = $this->app->make(AbilityRegistry::class);
        RegisterAbilities::register($abilities);
        $abilities->add(
            // Gates on a record that RegisterAbilities defines, declared so the central gate and the Access groups page know them.
            new AbilityDefinition('manage-tenancies-on', 'register', 'Manage the tenancies of a lot', 'An owner of the lot today who may manage their own tenancies.', true, objectRule: true),
            new AbilityDefinition('move-out-self', 'register', 'Record one\'s own move-out', 'One\'s own open home stay, for someone who may record their own move-out.', true, objectRule: true),
        );
        // Which starter groups hold the register's abilities when a new BMS makes them (StarterGroups).
        $abilities->starterTicks([
            'view-roll' => [StarterGroups::ADMIN, StarterGroups::FINANCE, StarterGroups::AUDITORS],
            'view-register' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN, StarterGroups::CONVENORS, StarterGroups::AUDITORS],
            'manage-own-tenancies' => [StarterGroups::RESIDENTS],
            'record-own-move-out' => [StarterGroups::RESIDENTS],
            'edit-register' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'manage-groups' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'record-signatures' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'view-contacts' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::ADMIN, StarterGroups::AUDITORS],
            'add-contacts' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'view-final-accounts' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::AUDITORS],
            'mark-final-accounts' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS],
        ]);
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
                help: 'Members of these access groups belong to people from outside Bend by the nature of the job, and are never made leaving users. Comma list of access-group keys: the short key each group was given when it was made. Leave empty for none.',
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
                help: 'On My details a resident can record that they are visiting or house-sitting at another house, until about a date. That date may be at most this many whole months ahead. A longer stay goes to whoever keeps the register.',
                check: self::checked(StayController::maxMonths(...)),
            ),
        );

        // The made-up values a test site's seeded first versions hold (PolicySeeding).
        $this->app->make(SettingRegistry::class)->demoValues([
            'core.leaving_user_months' => '3',
            'core.groups_not_leaving' => StarterGroups::AUDITORS.','.StarterGroups::BOOKKEEPERS,
            Leavers::GRACE => '14',
            StayController::SETTING => '6',
        ]);
        $this->app->make(DemoSeeders::class)->add(RegisterSeeder::class);

        $this->menu($this->app->make(Menu::class));
        // The log-in panel's facts come from a view composer, not from the view (#220).
        View::composer('register::contacts._login', LoginPanelComposer::class);

        // Someone who has not yet checked their details sees the welcome first; after Core's own web middleware.
        $this->app->make(HttpKernel::class)->appendMiddlewareToGroup('web', WelcomeFirst::class);

        // A leaving user still sees and confirms their own details.
        $leaving = $this->app->make(LeavingUserPages::class);
        $leaving->allow('GET', 'me');
        $leaving->allow('PATCH', 'me');
        $leaving->allow('POST', 'me/confirm');

        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => NightlyJobs::add($schedule, 'register', 'register:leavers', '01:10'));

        if ($this->app->runningInConsole()) {
            $this->commands([Leavers::class]);
        }

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'register');

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }

    /** The Register fold-out, Contacts, Where I live and My details, and the owners' changes under Admin. */
    private function menu(Menu $menu): void
    {
        $menu->fold('register', 'Register', 10);
        $menu->add('register',
            // Overview lights on every register page but the roll and the report, which have their own items.
            new MenuItem('register', 'Overview', 'register.overview', 'view-register', order: 10,
                pattern: ['register.overview', 'register.lots.*', 'register.households.*', 'register.occupancies.*', 'register.final-accounts.index']),
            new MenuItem('register', 'NA Roll', 'register.roll', 'view-roll', order: 20),
            new MenuItem('register', 'Comings and goings', 'register.comings-and-goings', 'view-register', order: 30),
        );
        $menu->add(null,
            new MenuItem('register', 'Contacts', 'register.contacts.index', 'view-contacts', pattern: 'register.contacts.*', order: 20),
            // For someone who does not see the whole register: the lot they live on, sit for or own, or the list of them.
            new MenuItem('register', 'Where I live', function (Contact $user): ?string {
                if ($user->can('view-register') || $user->isLeavingUser()) {
                    return null;
                }
                $lots = app(WhoLivesWhere::class)->visibleLotIds($user);

                return match (count($lots)) {
                    0 => null,
                    1 => route('register.lots.show', $lots[0], false),
                    default => route('register.overview', [], false),
                };
            }, pattern: ['register.overview', 'register.lots.*'], order: 30),
            new MenuItem('register', 'My details', 'register.me', pattern: ['register.me', 'register.me.*', 'core.me.*'], order: 40),
        );
        // Owner changes nobody has checked yet count on the Admin badge too (#99).
        $menu->add('admin', new MenuItem('register', 'Changes by owners and residents', 'register.owner-changes.index', 'edit-register', pattern: 'register.owner-changes.*', order: 50,
            count: fn () => OwnerChange::query()->unchecked()->count(),
            countLabel: fn (int $n) => $n.' owner or resident '.Str::plural('change', $n)));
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
