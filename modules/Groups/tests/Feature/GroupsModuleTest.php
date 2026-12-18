<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Groups\Models\Group;

// Bend's groups are a base module of their own, always on, between Core and Register (#365).

it('is an always-on base module between Core and Register', function () {
    $definition = app(ModuleRegistry::class)->all()['groups'];
    expect($definition->switchable)->toBeFalse()
        ->and($definition->code())->toBe('groups');
});

it('serves the groups pages at /groups to holders of manage-groups', function () {
    $finance = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);
    $this->actingAs($finance)->get(route('groups.index', [], false))->assertOk();
    $this->get('/register/groups')->assertNotFound();
});

it('gives manage-groups to exactly the Finance Team and the Admin Team, and to a system admin', function () {
    foreach (['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors'] as $group) {
        expect(Gate::forUser(Contact::factory()->inGroup($group)->create())->allows('manage-groups'))
            ->toBe(in_array($group, ['finance-team', 'admin-team'], true), $group);
    }
    expect(Gate::forUser(Contact::factory()->systemAdmin()->create())->allows('manage-groups'))->toBeTrue()
        ->and(app(AbilityRegistry::class)->get('manage-groups')->module)->toBe('groups');
});

// The community group pages list people by name, so manage-groups requires view-contacts (#327), and a group
// that holds manage-groups from before without it does not open them.
it('keeps the group pages from a group that manages groups but may not see contacts', function () {
    expect(app(AbilityRegistry::class)->get('manage-groups')->requires)->toBe(['view-contacts']);

    $group = AccessGroup::factory()->create(['key' => 'groups-only', 'name' => 'Groups only']);
    (new AccessGroupAbility)->forceFill(['access_group_id' => $group->id, 'ability' => 'manage-groups'])->save();
    $keeper = Contact::factory()->create();
    $group->addMember($keeper, null);
    $this->actingAs($keeper);

    $this->get('/groups')->assertForbidden();
    $this->get('/groups/'.Group::factory()->create()->id)->assertForbidden();
});

// Who may use a route is part of the route (#188), as for the register's.
it('gives every Groups route an ability that exists', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->getActionName(), 'Modules\\Groups\\'));
    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        $abilities = array_values(array_map(
            fn (string $m) => explode(',', substr($m, 4))[0],
            array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'can:')),
        ));
        expect($abilities)->not->toBeEmpty("{$route->uri()} names no ability");
        foreach ($abilities as $ability) {
            expect(app(AbilityRegistry::class)->get($ability) !== null || Gate::has($ability))->toBeTrue("{$route->uri()} names an unknown ability '{$ability}'");
        }
    }
});

// Every column of the groups' tables that points at a contact or a row has a foreign key (#176). This reads the
// schema without running DDL (CLAUDE.md, rule 13).
it('points every column of the groups tables that names a contact or row at its table', function () {
    $missing = [];
    foreach (['groups', 'group_memberships'] as $table) {
        $keyed = collect(Schema::getForeignKeys($table))->map(fn (array $key) => $key['columns'])->all();
        foreach (Schema::getColumnListing($table) as $column) {
            if ((str_ends_with($column, '_by') || str_ends_with($column, '_id')) && ! in_array([$column], $keyed, true)) {
                $missing[] = "{$table}.{$column}";
            }
        }
    }

    expect($missing)->toBe([]);
});
