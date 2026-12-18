<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Tests\TestCase;

uses(TestCase::class);

/*
 * Every ability that changes something requires the abilities that let one see the pages it is used on
 * (ruling of 17 December 2026, #285), so a group never acts on what it cannot see. Two checks keep it:
 *
 * 1. Every change ability either names its view abilities in AbilityDefinition::$requires, or is listed
 *    below with the reason it has none. A new change ability fails here until someone decides.
 * 2. A controller is one set of pages. Every change ability a controller checks (Gate::authorize in its
 *    code, or a `can:` middleware on its routes) requires every view ability the same controller checks.
 */

/** Change abilities with no view ability to require, with the reason. */
const CHANGE_ABILITIES_WITHOUT_A_VIEW = [
    'manage-ip-blocks' => 'its own page, the blocked addresses, which nothing else shows',
    'edit-my-details' => 'one\'s own My details page, which needs no ability',
    'manage-own-tenancies' => 'one\'s own lot, which see-lot opens to its owner',
    'record-own-move-out' => 'one\'s own home on My details',
    'record-own-hours' => 'one\'s own hours on the record page',
    'record-for-others' => 'the record page, which needs no view ability',
    'add-task' => 'the task lists, which need no view ability',
    'use-board' => 'the job board, which needs no view ability',
    'manage-any-group-tasks' => 'the task lists and job board, which need no view ability',
    'manage-convened-group-tasks' => 'the task lists and job board, which need no view ability',
    'review-tasks' => 'the task lists, which need no view ability',
    'check-convenor-board-jobs' => 'the job board, which needs no view ability',
    'manage-convened-group-members' => 'shows only the convened groups\' members, and names only in the add form (#363)',
    'manage-paper-sheets' => 'its own pages, the paper sheets, which nothing else shows',
    'withdraw-any-entry' => 'entries on the record, paper-sheet and doubles pages; only the doubles page needs a view ability (view-wh-periods), which it is not tied to',
];

/** @return list<AbilityDefinition> */
function prereqChangeAbilities(): array
{
    return array_values(array_filter(app(AbilityRegistry::class)->tickable(), fn (AbilityDefinition $a) => $a->changes));
}

/** @return array<string, list<string>> controller class => the tickable abilities it or its routes check */
function prereqAbilitiesByController(): array
{
    $registry = app(AbilityRegistry::class);
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $controller = $route->getControllerClass();
        if ($controller === null || ! str_starts_with($controller, 'Modules\\')) {
            continue;
        }
        if (! isset($found[$controller])) {
            $source = (string) file_get_contents((string) (new ReflectionClass($controller))->getFileName());
            preg_match_all("/Gate::authorize\\('([a-z0-9-]+)'/", $source, $m);
            $found[$controller] = $m[1];
        }
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:')) {
                $found[$controller][] = explode(',', substr($middleware, 4))[0];
            }
        }
    }

    return array_map(fn (array $keys) => array_values(array_unique(array_filter($keys,
        fn (string $key) => $registry->get($key) !== null && ! $registry->get($key)->objectRule))), $found);
}

it('gives every change ability its view abilities, or lists why it has none', function () {
    $undecided = [];
    foreach (prereqChangeAbilities() as $ability) {
        if ($ability->requires === [] && ! array_key_exists($ability->key, CHANGE_ABILITIES_WITHOUT_A_VIEW)) {
            $undecided[] = $ability->key;
        }
    }

    expect($undecided)->toBe([]);
});

it('lists only change abilities that exist and require nothing', function () {
    $registry = app(AbilityRegistry::class);
    foreach (array_keys(CHANGE_ABILITIES_WITHOUT_A_VIEW) as $key) {
        $ability = $registry->get($key);
        expect($ability)->not->toBeNull("{$key} is listed but not declared")
            ->and($ability?->changes)->toBeTrue("{$key} is listed but changes nothing")
            ->and($ability?->requires)->toBe([], "{$key} is listed but requires something");
    }
});

it('requires only abilities that change nothing', function () {
    $registry = app(AbilityRegistry::class);
    foreach ($registry->all() as $ability) {
        foreach ($ability->requires as $key) {
            expect($registry->get($key)?->changes)->toBeFalse("{$ability->key} requires {$key}, which changes things");
        }
    }
});

it('makes each change ability of a controller require the view abilities of the same controller', function () {
    $registry = app(AbilityRegistry::class);
    $byController = prereqAbilitiesByController();
    expect($byController)->not->toBeEmpty();

    $missing = [];
    foreach ($byController as $controller => $keys) {
        $views = array_filter($keys, fn (string $key) => ! $registry->get($key)->changes);
        foreach ($keys as $key) {
            if (! $registry->get($key)->changes) {
                continue;
            }
            foreach (array_diff($views, $registry->get($key)->requires) as $view) {
                $missing[] = class_basename($controller).": {$key} without {$view}";
            }
        }
    }

    expect($missing)->toBe([]);
});
