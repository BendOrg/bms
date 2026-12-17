<?php

use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\Access;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;

it('lets a resident record their own hours but not edit the register', function () {
    $resident = Contact::factory()->inGroup('residents')->create();

    expect(Gate::forUser($resident)->allows('record-own-hours'))->toBeTrue()
        ->and(Gate::forUser($resident)->allows('edit-register'))->toBeFalse();
});

it('lets a user in no group sign in and read My details, but not save them', function () {
    $user = Contact::factory()->inNoGroup()->create(['password' => 'a-made-up-password-1']);

    $this->post('/login', ['email' => $user->email, 'password' => 'a-made-up-password-1'])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);

    $this->get('/me')->assertOk()->assertSee($user->first_name);
    $this->patch('/me', ['first_name' => 'Changed'])->assertForbidden();
    expect($user->fresh()->first_name)->not->toBe('Changed');
});

it('refuses an auditor every ability that changes something', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();

    $changes = collect(app(AbilityRegistry::class)->tickable())->filter(fn ($a) => $a->changes);
    expect($changes)->not->toBeEmpty();
    foreach ($changes as $ability) {
        expect(Gate::forUser($auditor)->allows($ability->key))->toBeFalse("The auditor may {$ability->key}");
    }
});

it('takes every ability away from a withdrawn contact, at once', function () {
    $person = Contact::factory()->inGroup('finance-team', 'bookkeepers')->create();
    expect(app(Access::class)->abilitiesOf($person))->not->toBeEmpty();

    $person->withdraw('Made-up duplicate');

    expect(app(Access::class)->abilitiesOf($person))->toBe([])
        ->and(Gate::forUser($person)->allows('view-audit'))->toBeFalse()
        ->and($person->fresh()->hasLogin())->toBeFalse()
        ->and(AccessGroupMember::query()->current()->where('contact_id', $person->id)->count())->toBe(0)
        ->and(AccessGroupMember::query()->where('contact_id', $person->id)->count())->toBe(2);
});
