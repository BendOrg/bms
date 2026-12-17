<?php

use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Access\AbilityRegistry;
use Modules\Register\Http\Middleware\LotOwnerControls;

/*
 * Who may use a Register route is part of the route (#188): each one has a `can:` middleware naming an
 * ability, so an action added later cannot forget its gate line. The few listed here decide per record or
 * are for system admins only, which no route middleware can say; their actions check it themselves.
 */

/** Routes without a `can:` middleware, with the reason. */
const REGISTER_ROUTES_CHECKED_IN_THE_ACTION = [
    'GET me' => 'one\'s own details: anyone signed in reads them',
    'PATCH me' => 'one\'s own details: MyDetailsController refuses a read-only log-in',
    'POST me/confirm' => 'one\'s own details: MyDetailsController refuses a read-only log-in',
    'GET me/homes/{occupancy}/move-out' => 'move-out-self needs the stay: SelfMoveOutController checks it',
    'POST me/homes/{occupancy}/move-out' => 'move-out-self needs the stay: SelfMoveOutController checks it',
    'GET register/role-help' => 'the help beside a role on the move-in form tells nothing about a person (#130)',
    'GET register' => 'sends someone who may not see the register to their own lot or their details',
    'GET register/lots/{lot}' => 'see-lot needs the lot: LotController checks it',
    'GET contacts/{contact}' => 'see-person needs the contact: ContactController checks it',
    'POST contacts/{contact}/login' => 'a system admin\'s, which is not an ability: ContactLoginController checks it',
    'POST contacts/{contact}/two-step/reset' => 'a system admin\'s, which is not an ability: ContactLoginController checks it',
    'PATCH contacts/{contact}/switch-off' => 'a system admin\'s, which is not an ability: ContactLoginController checks it',
    'PATCH contacts/{contact}/switch-on' => 'a system admin\'s, which is not an ability: ContactLoginController checks it',
];

/** @return array<string, RouteDefinition> Register's routes by "METHOD uri" */
function raRegisterRoutes(): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->getActionName(), 'Modules\\Register\\')) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes["{$method} {$route->uri()}"] = $route;
        }
    }

    return $routes;
}

/** @return list<string> the abilities a route's `can:` middleware names */
function raRouteAbilities(RouteDefinition $route): array
{
    return array_values(array_map(
        fn (string $m) => explode(',', substr($m, 4))[0],
        array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'can:')),
    ));
}

it('gives every Register route an ability, or lists it with the reason', function () {
    $routes = raRegisterRoutes();
    expect($routes)->not->toBeEmpty();

    $missing = [];
    foreach ($routes as $key => $route) {
        if (raRouteAbilities($route) === [] && ! array_key_exists($key, REGISTER_ROUTES_CHECKED_IN_THE_ACTION)) {
            $missing[] = $key;
        }
    }

    expect($missing)->toBe([]);
});

it('names only abilities that exist', function () {
    foreach (raRegisterRoutes() as $key => $route) {
        foreach (raRouteAbilities($route) as $ability) {
            // A tickable ability is in the registry; an object rule such as manage-tenancies-on is a Gate::define.
            expect(app(AbilityRegistry::class)->get($ability) !== null || Gate::has($ability))->toBeTrue("{$key} names an unknown ability '{$ability}'");
        }
    }
});

it('lists only routes that exist and have no ability', function () {
    $routes = raRegisterRoutes();

    foreach (array_keys(REGISTER_ROUTES_CHECKED_IN_THE_ACTION) as $key) {
        expect($routes)->toHaveKey($key);
        expect(raRouteAbilities($routes[$key]))->toBe([], "{$key} has an ability: take it off the list");
    }
});

it('checks the owner\'s right to the lot once for every /my-lots route', function () {
    $owners = array_filter(raRegisterRoutes(), fn (RouteDefinition $r) => str_starts_with($r->uri(), 'my-lots/{lot}'));
    expect($owners)->not->toBeEmpty();

    foreach ($owners as $key => $route) {
        expect($route->gatherMiddleware())->toContain('can:manage-tenancies-on,lot', LotOwnerControls::class);
    }
});
