<?php

/*
 * The seams where modules meet Core (#134, #135, #136, #140, #143): each module adds its menu entries, nightly
 * jobs, leaving-user pages, starter ticks, demo values and demo seeder from its own service provider, and a
 * switched-off module goes quiet in all of them.
 */

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\LeavingUserPages;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\DemoSeeders;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Pages\Menu;
use Modules\Core\Pages\MenuItem;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use Modules\Groups\Seeders\GroupsSeeder;
use Modules\Register\Seeders\RegisterSeeder;
use Modules\WorkHours\Seeders\WorkHoursSeeder;
use Tests\Support\SourceScan;

function seams_nightly(string $command): Event
{
    return collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains($e->command, $command))
        ?? throw new RuntimeException("No scheduled {$command}.");
}

it('draws the menu in the modules\' order: Register, Contacts, My details, Groups, Work hours, Admin', function () {
    $html = $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/me')->assertOk()->getContent();

    $at = array_map(fn (string $text) => strpos($html, $text), ['>Register <span', 'href="/contacts"', 'href="/me"', 'href="/groups"', '>Work hours <span', '>Admin <span']);
    expect($at)->not->toContain(false)
        ->and($at)->toBe(collect($at)->sort()->values()->all());
});

it('hides the menu items of a switched-off module, wherever they sit', function () {
    app(ModuleRegistry::class)->define(new ModuleDefinition('test', 'Test module', 'For tests.', []));
    app(Menu::class)->add('admin', new MenuItem('test', 'Made-up test page', fn () => '/made-up-test', order: 65));
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    $this->get('/me')->assertSee('href="/made-up-test"', false);

    app(ModuleRegistry::class)->switchTo('test', false, 'Test');
    $this->get('/me')->assertDontSee('href="/made-up-test"', false)->assertSee('href="/policies"', false);
});

it('counts a module\'s Admin page as an Admin page, whoever may open it', function () {
    $menu = app(Menu::class);
    // The menu matches route names, so each request is given the route it would reach (#223).
    $routed = function (string $path): Request {
        $request = Request::create($path);
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);

        return $request;
    };

    expect($menu->isOnPageOf('admin', $routed('/owner-changes')))->toBeTrue()
        ->and($menu->isOnPageOf('admin', $routed('/policies/work-contributions')))->toBeTrue()
        ->and($menu->isOnPageOf('admin', $routed('/access-groups/3')))->toBeTrue()
        ->and($menu->isOnPageOf('admin', $routed('/me')))->toBeFalse()
        ->and($menu->isOnPageOf('admin', $routed('/register')))->toBeFalse();
});

it('refuses an item in a fold-out nobody declared', function () {
    expect(fn () => app(Menu::class)->add('no-such-fold', new MenuItem('core', 'X', 'core.audit.index')))
        ->toThrow(InvalidArgumentException::class, 'no-such-fold');
});

it('keeps every route of a switchable module behind its switch', function () {
    $modules = app(ModuleRegistry::class)->switchable();
    expect($modules)->not->toBeEmpty();

    $folders = [];
    foreach (glob(SourceScan::root().'/modules/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $folders[strtolower(basename($dir))] = basename($dir);
    }

    $missing = [];
    $checked = 0;
    foreach ($modules as $key => $definition) {
        $folder = $folders[$key] ?? throw new RuntimeException("The module '{$key}' has no folder modules/<Name> whose name is its key.");
        foreach (Route::getRoutes() as $route) {
            $controller = $route->getControllerClass();
            if ($controller === null || ! str_starts_with($controller, "Modules\\{$folder}\\")) {
                continue;
            }
            $checked++;
            $name = implode('|', $route->methods()).' '.$route->uri();
            if (! in_array("module:{$key}", $route->gatherMiddleware(), true)) {
                $missing[] = $name;
            }
        }
    }

    expect($checked)->toBeGreaterThan(30)
        ->and($missing)->toBe([], 'A switchable module\'s routes carry its module:<key> middleware.');
});

it('runs a switched-off module\'s nightly jobs no more', function () {
    $mint = seams_nightly('wh:mint-periods');
    expect($mint->filtersPass(app()))->toBeTrue()
        ->and(seams_nightly('register:leavers')->filtersPass(app()))->toBeTrue();

    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');

    expect($mint->filtersPass(app()))->toBeFalse()
        ->and(seams_nightly('register:leavers')->filtersPass(app()))->toBeTrue();
});

it('refuses to switch off a module another switched-on module requires, and to switch that one on without it', function () {
    $modules = app(ModuleRegistry::class);
    $modules->define(new ModuleDefinition('base', 'Base', 'For tests.', []));
    $modules->define(new ModuleDefinition('upper', 'Upper', 'For tests.', [], requires: ['base']));

    expect(fn () => $modules->switchTo('base', false, 'Test'))->toThrow(InvalidArgumentException::class, 'Upper needs Base: switch Upper off first.');

    $modules->switchTo('upper', false, 'Test');
    $modules->switchTo('base', false, 'Test');
    expect($modules->isOn('base'))->toBeFalse()
        ->and(fn () => $modules->switchTo('upper', true, 'Test'))->toThrow(InvalidArgumentException::class, 'Upper needs Base: switch Base on first.');
});

it('says on the Modules page why a module cannot be switched off', function () {
    $modules = app(ModuleRegistry::class);
    $modules->define(new ModuleDefinition('base', 'Base', 'For tests.', []));
    $modules->define(new ModuleDefinition('upper', 'Upper', 'For tests.', [], requires: ['base']));

    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())
        ->post('/modules/base/switch', ['state' => 'off', 'note' => 'Test', 'module' => 'base'])
        ->assertRedirect('/modules')
        ->assertSessionHasErrors(['note' => 'Upper needs Base: switch Upper off first.']);
    expect($modules->isOn('base'))->toBeTrue();
});

it('opens to leaving users the pages the modules list, and those only', function () {
    $allowed = collect(app(LeavingUserPages::class)->all())->map(fn (array $p) => implode(' ', $p))->sort()->values()->all();

    // What a leaving user could reach before the list moved into the modules (#143).
    expect($allowed)->toBe(collect([
        'GET /', 'GET me', 'PATCH me', 'POST me/confirm', 'GET me/email', 'POST me/email', 'GET me/email/{token}', 'POST me/email/{token}',
        'GET me/two-step', 'POST me/two-step', 'GET me/two-step/codes', 'POST me/two-step/codes', 'GET login/two-step', 'POST login/two-step',
        'GET work-hours', 'GET login', 'POST login', 'POST logout', 'GET password/set/{token}', 'POST password/set',
    ])->sort()->values()->all());

    // Each names a route that exists, so a renamed route does not leave a dead entry behind.
    foreach (app(LeavingUserPages::class)->all() as [$method, $uri]) {
        $exists = collect(Route::getRoutes())->contains(fn ($route) => $route->uri() === $uri && in_array($method, $route->methods(), true));
        expect($exists)->toBeTrue("{$method} {$uri} is no route");
    }
});

it('turns a leaving user away from other pages in words that name no module (#341)', function () {
    $this->actingAs(Contact::factory()->leavingUser()->create());

    $this->get('/policies')->assertForbidden()
        ->assertSee('A leaving user sees only the few pages kept open to them')->assertDontSee('work hours');
});

it('knows the register\'s two record rules as object rules', function () {
    foreach (['manage-tenancies-on', 'move-out-self'] as $key) {
        expect(app(AbilityRegistry::class)->get($key)?->objectRule)->toBeTrue($key);
    }
});

it('lists the abilities no current group holds, and ticks none of them', function () {
    StarterGroups::ensureAll();
    $this->artisan('bms:unheld-abilities')->expectsOutputToContain('Every ability is held')->assertSuccessful();

    $abilities = app(AbilityRegistry::class);
    $abilities->add(new AbilityDefinition('made-up-new-ability', 'core', 'A made-up new ability', 'For tests.', false));
    $abilities->starterTicks(['made-up-new-ability' => [StarterGroups::AUDITORS]]);
    $ticks = AccessGroupAbility::query()->count();

    $this->artisan('bms:unheld-abilities')->expectsOutputToContain('made-up-new-ability')->assertSuccessful();
    expect(AccessGroupAbility::query()->count())->toBe($ticks)
        ->and(AccessGroupAbility::query()->where('ability', 'made-up-new-ability')->exists())->toBeFalse();
});

it('takes each starter group\'s ticks from the modules, and refuses ticks for an ability nobody declared', function () {
    $auditors = collect(StarterGroups::all())->firstWhere('key', StarterGroups::AUDITORS)['abilities'];

    expect($auditors)->toContain('view-audit', 'view-register', 'view-wh-periods')
        ->and(fn () => app(AbilityRegistry::class)->starterTicks(['no-such-ability' => [StarterGroups::FINANCE]]))
        ->toThrow(LogicException::class, 'no-such-ability');
});

it('runs the modules\' demo seeders in the order of their layers', function () {
    expect(app(DemoSeeders::class)->all())->toBe([GroupsSeeder::class, RegisterSeeder::class, WorkHoursSeeder::class]);
});

it('refuses to seed a policy whose setting has no made-up value', function () {
    app(PolicyRegistry::class)->declare(new PolicyDefinition('made-up-test-policy', 'core', 'Made-up test policy'));
    app(SettingRegistry::class)->define(new SettingDefinition('test.no_demo', 'core', 'No demo value', 'number', policy: 'made-up-test-policy'));

    expect(fn () => PolicySeeding::values('made-up-test-policy'))->toThrow(RuntimeException::class, "No made-up value for the setting 'test.no_demo'");
});

it('lights up one menu item per page, the one whose pattern fits the page most closely', function () {
    $user = Contact::factory()->inGroup('finance-team')->create();
    $lit = fn (string $routeName) => collect(app(Menu::class)->entries($user, $routeName))
        ->flatMap(fn (array $entry) => $entry['kind'] === 'fold' ? $entry['items'] : [$entry])
        ->where('current', true)->pluck('label')->all();

    expect($lit('wh.periods.show'))->toBe(['Hours periods'])
        ->and($lit('wh.periods.summary'))->toBe(['Period overview'])
        ->and($lit('wh.exemptions.index'))->toBe(['Exemptions'])
        ->and($lit('wh.my-hours'))->toBe(['My hours'])
        ->and($lit('wh.tasks.index'))->toBe(['Task lists'])
        ->and($lit('wh.board.mine'))->toBe(['Job board'])
        // A Work hours page with no item of its own falls to the widest one.
        ->and($lit('wh.record'))->toBe(['My hours']);
});
