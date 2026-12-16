<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

/*
 * CLAUDE.md rule 8: the auditor reads and never changes (#158). The auditors' group is marked read-only, and
 * the model refuses whatever would let one of its members change something, whoever clicks.
 */

beforeEach(function () {
    StarterGroups::ensureAll();
    $this->admin = Contact::factory()->systemAdmin()->create();
});

function readOnlyGroup(): AccessGroup
{
    return AccessGroup::query()->where('read_only', true)->sole();
}

/** @return list<string> */
function changingAbilities(): array
{
    return collect(app(AbilityRegistry::class)->all())->filter(fn ($d) => $d->changes && ! $d->objectRule)->pluck('key')->values()->all();
}

it('makes the starter groups that only read read-only, holding no changing ability', function () {
    $registry = app(AbilityRegistry::class);
    foreach (StarterGroups::all() as $starter) {
        $group = AccessGroup::query()->where('key', $starter['key'])->sole();
        expect($group->read_only)->toBe(in_array($starter['key'], StarterGroups::readOnlyKeys(), true));
        if ($group->read_only) {
            foreach ($starter['abilities'] as $ability) {
                expect($registry->get($ability)->changes)->toBeFalse("{$starter['key']} would hold {$ability}");
            }
        }
    }
    expect(StarterGroups::readOnlyKeys())->not->toBeEmpty();
});

it('never ticks an ability that changes things on a read-only group', function () {
    $group = readOnlyGroup();
    foreach (changingAbilities() as $ability) {
        expect(fn () => $group->tick($ability, $this->admin))->toThrow(DomainException::class);
    }
    expect($group->changesThings())->toBeFalse();

    // And not through the page either.
    $this->actingAs($this->admin)->post("/access-groups/{$group->key}/tick", ['ability' => 'edit-register'])->assertSessionHasErrors('ability');
    expect($group->abilities()->where('ability', 'edit-register')->exists())->toBeFalse();
});

it('keeps a member of a read-only group out of every group that changes things, both ways round', function () {
    $auditor = Contact::factory()->inNoGroup()->create();
    readOnlyGroup()->addMember($auditor, $this->admin);
    $finance = AccessGroup::query()->where('key', 'finance-team')->sole();

    expect(fn () => $finance->addMember($auditor, $this->admin))->toThrow(DomainException::class);

    $officer = Contact::factory()->inGroup('finance-team')->create();
    expect(fn () => readOnlyGroup()->addMember($officer, $this->admin))->toThrow(DomainException::class);

    // A group that only reads may still be shared.
    $reader = new AccessGroup(['key' => 'made-up-readers', 'name' => 'Made-up readers', 'description' => 'Reads']);
    $reader->save();
    $reader->tick('view-audit', $this->admin);
    $reader->addMember($auditor, $this->admin);

    // Nor may that shared group later be given a changing ability.
    expect(fn () => $reader->tick('edit-register', $this->admin))->toThrow(DomainException::class);
});
