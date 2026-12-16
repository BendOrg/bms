<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

$matrix = [
    'view-register' => ['finance-team', 'bookkeepers', 'admin-team', 'convenors', 'auditors'],
    'view-roll' => ['admin-team', 'finance-team', 'auditors'],
    'manage-own-tenancies' => ['residents'],
    'record-own-move-out' => ['residents'],
    'edit-register' => ['finance-team', 'admin-team'],
    'manage-groups' => ['finance-team', 'admin-team'],
    'record-signatures' => ['finance-team', 'admin-team'],
    'view-contacts' => ['finance-team', 'bookkeepers', 'admin-team', 'auditors'],
    'add-contacts' => ['finance-team', 'admin-team'],
    'view-final-accounts' => ['finance-team', 'bookkeepers', 'auditors'],
    'mark-final-accounts' => ['finance-team', 'bookkeepers'],
];

it('gives each register ability to exactly the starter groups the map names, and every one to a system admin', function () use ($matrix) {
    // Each starter group, a system admin in no group, a leaving user and a contact with no log-in.
    $people = [
        ...array_map(fn (string $group) => [$group, Contact::factory()->inGroup($group)->create()],
            ['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors']),
        ['system-admin', Contact::factory()->systemAdmin()->create()],
        ['leaving-user', Contact::factory()->leavingUser()->create()],
        ['none', Contact::factory()->withoutLogin()->create(['email' => 'none@example.test'])],
    ];
    foreach ($matrix as $gate => $allowed) {
        foreach ($people as [$who, $user]) {
            expect(Gate::forUser($user)->allows($gate))
                ->toBe($who === 'system-admin' || in_array($who, $allowed, true), "$gate for {$who}");
        }
    }
});

it('lets anyone see their own person, and the roll viewers see everyone', function () {
    $neighbour = Contact::factory()->inGroup('residents')->create();
    $own = $neighbour;
    $other = Contact::factory()->create();
    $secretary = Contact::factory()->inGroup('admin-team')->create();
    $sitter = Contact::factory()->inGroup('house-sitters')->create();

    expect(Gate::forUser($neighbour)->allows('see-person', $own))->toBeTrue()
        ->and(Gate::forUser($neighbour)->allows('see-person', $other))->toBeFalse()
        ->and(Gate::forUser($sitter)->allows('see-person', $other))->toBeFalse()
        ->and(Gate::forUser($secretary)->allows('see-person', $other))->toBeTrue();
});

it('does not let a withdrawn carer or a withdrawn cared-for person grant see-person', function () {
    $user = Contact::factory()->inGroup('residents')->create();
    $carer = $user;
    $child = Contact::factory()->caredForBy($carer)->create();

    expect(Gate::forUser($user)->allows('see-person', $child))->toBeTrue();

    $child->withdraw('Entered by mistake');
    expect(Gate::forUser($user->fresh())->allows('see-person', $child->fresh()))->toBeFalse();

    $user2 = Contact::factory()->inGroup('residents')->create();
    $carer2 = $user2;
    $child2 = Contact::factory()->caredForBy($carer2)->create();
    $carer2->withdraw('Entered by mistake');

    expect(Gate::forUser($user2->fresh())->allows('see-person', $child2->fresh()))->toBeFalse();
});

it('labels the owner tenancy ability for every role', function () {
    $ability = app(AbilityRegistry::class)->get('manage-own-tenancies');
    expect($ability->label)->toBe('Move people in and out of a lot you own');
});
