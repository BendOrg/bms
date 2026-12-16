<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

// A write ability may need its read ability: a group ticks the read one first and keeps it while the
// write one is ticked (#190). Ticks are data an officer changes, so the rule is checked when they change.

it('names only abilities that can be ticked as prerequisites', function () {
    $registry = app(AbilityRegistry::class);
    foreach ($registry->all() as $ability) {
        foreach ($ability->requires as $key) {
            expect($registry->get($key))->not->toBeNull("{$ability->key} requires {$key}, which is not declared")
                ->and($registry->get($key)?->objectRule)->toBeFalse("{$ability->key} requires {$key}, an object rule")
                ->and($key)->not->toBe($ability->key);
        }
    }
});

it('gives every starter group the prerequisites of what it ticks', function () {
    $registry = app(AbilityRegistry::class);
    $broken = [];
    foreach (StarterGroups::all() as $group) {
        foreach ($group['abilities'] as $key) {
            foreach (array_diff($registry->get($key)?->requires ?? [], $group['abilities']) as $missing) {
                $broken[] = "{$group['key']}: {$key} without {$missing}";
            }
        }
    }

    expect($broken)->toBe([]);
});

it('makes the starter groups whatever order the modules declared their abilities in', function () {
    StarterGroups::ensureAll();

    expect(AccessGroup::query()->where('key', 'admin-team')->sole()->abilities()->pluck('ability')->all())
        ->toContain('edit-register', 'view-contacts', 'view-register');
});

it('declares edit-register to need view-register and view-contacts', function () {
    expect(app(AbilityRegistry::class)->get('edit-register')?->requires)->toBe(['view-register', 'view-contacts'])
        ->and(app(AbilityRegistry::class)->get('add-contacts')?->requires)->toBe(['view-contacts'])
        ->and(app(AbilityRegistry::class)->get('mark-final-accounts')?->requires)->toBe(['view-final-accounts']);
});

describe('on the Access groups page', function () {
    beforeEach(function () {
        $registry = new AbilityRegistry;
        $registry->add(
            new AbilityDefinition('see-x', 'core', 'See X', 'Test ability.', false),
            new AbilityDefinition('edit-x', 'core', 'Change X', 'Test ability.', true, requires: ['see-x']),
        );
        app()->instance(AbilityRegistry::class, $registry);
        $this->group = AccessGroup::factory()->create(['key' => 'x-team', 'name' => 'X Team']);
        $this->actingAs(Contact::factory()->systemAdmin()->create());
    });

    it('refuses a tick whose prerequisite the group lacks, with a clear message', function () {
        $this->post('/access-groups/x-team/tick', ['ability' => 'edit-x'])
            ->assertSessionHasErrors(['ability' => "'Change X' needs 'See X' too: tick it for X Team first."]);
        expect($this->group->abilities()->count())->toBe(0);

        $this->post('/access-groups/x-team/tick', ['ability' => 'see-x'])->assertSessionHasNoErrors();
        $this->post('/access-groups/x-team/tick', ['ability' => 'edit-x'])->assertSessionHasNoErrors();
        expect($this->group->abilities()->pluck('ability')->sort()->values()->all())->toBe(['edit-x', 'see-x']);
    });

    it('refuses to untick a prerequisite while what needs it is ticked', function () {
        $this->post('/access-groups/x-team/tick', ['ability' => 'see-x']);
        $this->post('/access-groups/x-team/tick', ['ability' => 'edit-x']);

        $this->post('/access-groups/x-team/untick', ['ability' => 'see-x', 'reason' => 'Tidying'])
            ->assertSessionHasErrors(['ability' => "X Team also has 'Change X', which needs 'See X': untick that first."]);
        expect($this->group->abilities()->count())->toBe(2);

        $this->post('/access-groups/x-team/untick', ['ability' => 'edit-x', 'reason' => 'Tidying'])->assertSessionHasNoErrors();
        $this->post('/access-groups/x-team/untick', ['ability' => 'see-x', 'reason' => 'Tidying'])->assertSessionHasNoErrors();
        expect($this->group->abilities()->count())->toBe(0);
    });
});
