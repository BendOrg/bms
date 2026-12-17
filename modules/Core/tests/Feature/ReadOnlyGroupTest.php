<?php

use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/*
 * CLAUDE.md rule 8: the auditor reads and never changes (#158). The auditors' group is marked read-only, and
 * the model refuses whatever would let one of its members change something, whoever clicks.
 */

beforeEach(function () {
    StarterGroups::ensureAll();
    $this->admin = Contact::factory()->systemAdmin()->create();
});

function rogReadOnlyGroup(): AccessGroup
{
    return AccessGroup::query()->where('read_only', true)->sole();
}

/** @return list<string> */
function rogChangingAbilities(): array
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
    $group = rogReadOnlyGroup();
    foreach (rogChangingAbilities() as $ability) {
        expect(fn () => $group->tick($ability, $this->admin))->toThrow(DomainException::class);
    }
    expect($group->changesThings())->toBeFalse();

    // And not through the page either.
    $this->actingAs($this->admin)->post("/access-groups/{$group->key}/tick", ['ability' => 'edit-register'])->assertSessionHasErrors('ability');
    expect($group->abilities()->where('ability', 'edit-register')->exists())->toBeFalse();
});

it('keeps a member of a read-only group out of every group that changes things, both ways round', function () {
    $auditor = Contact::factory()->inNoGroup()->create();
    rogReadOnlyGroup()->addMember($auditor, $this->admin);
    $finance = AccessGroup::query()->where('key', 'finance-team')->sole();

    expect(fn () => $finance->addMember($auditor, $this->admin))->toThrow(DomainException::class);

    $officer = Contact::factory()->inGroup('finance-team')->create();
    expect(fn () => rogReadOnlyGroup()->addMember($officer, $this->admin))->toThrow(DomainException::class);

    // A group that only reads may still be shared.
    $reader = new AccessGroup(['key' => 'made-up-readers', 'name' => 'Made-up readers', 'description' => 'Reads']);
    $reader->save();
    $reader->tick('view-audit', $this->admin);
    $reader->addMember($auditor, $this->admin);

    // Nor may that shared group later be given a changing ability.
    expect(fn () => $reader->tick('edit-register', $this->admin))->toThrow(DomainException::class);
});

it('never puts a system admin into a read-only group, on the page or in the model (#158)', function () {
    $other = Contact::factory()->systemAdmin()->inNoGroup()->create();

    expect(fn () => rogReadOnlyGroup()->addMember($other, $this->admin))->toThrow(DomainException::class, 'system admin');
    // Not even themselves: a system admin passes every ability check, so the group would no longer only read.
    $this->actingAs($this->admin)->post('/access-groups/'.rogReadOnlyGroup()->key.'/members', ['contact_id' => $other->id])
        ->assertSessionHasErrors('contact_id');
    expect(rogReadOnlyGroup()->members()->where('contact_id', $other->id)->exists())->toBeFalse();
});

it('never makes a member of a read-only group a system admin (#158)', function () {
    $auditor = Contact::factory()->inNoGroup()->create(['email' => 'reader@example.test']);
    rogReadOnlyGroup()->addMember($auditor, $this->admin);
    $message = "{$auditor->name} is in ".rogReadOnlyGroup()->name.', which only reads, so they cannot be a system admin.';

    $this->actingAs($this->admin)->post("/contacts/{$auditor->id}/login", ['login' => 'system_admin'])
        ->assertSessionHasErrors(['login' => $message]);
    $this->post("/contacts/{$auditor->id}/login", ['login' => 'system_admin'], ['HX-Request' => 'true'])->assertOk()->assertSee($message);
    expect($auditor->fresh()->isSystemAdmin())->toBeFalse();

    // Nor from the server, nor by saving the model.
    $this->artisan('bms:make-system-admin', ['email' => 'reader@example.test'])->expectsOutputToContain('only reads')->assertFailed();
    $fresh = $auditor->fresh();
    $fresh->login = LoginKind::SystemAdmin;
    expect(fn () => $fresh->save())->toThrow(DomainException::class);
    expect($auditor->fresh()->isSystemAdmin())->toBeFalse();
});

it('never gives a new log-in as system admin in a read-only group (#158)', function () {
    $person = Contact::factory()->withoutLogin()->create(['email' => 'new-reader@example.test']);

    $this->actingAs($this->admin)->post("/contacts/{$person->id}/login", ['login' => 'system_admin', 'groups' => [rogReadOnlyGroup()->key]])
        ->assertSessionHasErrors('login');

    expect($person->fresh()->hasLogin())->toBeFalse()
        ->and(rogReadOnlyGroup()->members()->where('contact_id', $person->id)->exists())->toBeFalse();
});
