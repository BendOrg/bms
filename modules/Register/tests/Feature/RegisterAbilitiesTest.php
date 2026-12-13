<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

$matrix = [
    'view-register' => ['treasurer', 'bookkeeper', 'secretary', 'convenor', 'auditor'],
    'edit-register' => ['treasurer', 'secretary'],
    'record-signatures' => ['treasurer', 'secretary'],
    'view-contacts' => ['treasurer', 'bookkeeper', 'secretary', 'auditor'],
    'final-accounts' => ['treasurer', 'bookkeeper', 'auditor'],
    'view-birthdates' => ['treasurer', 'bookkeeper', 'secretary', 'auditor'],
];

it('gives each gate to exactly the levels the ruling names', function () use ($matrix) {
    foreach ($matrix as $gate => $allowed) {
        // Each stand-in group, plus a leaving user and a contact with no log-in (in no group).
        $people = [
            ...array_map(fn (string $group) => [$group, Contact::factory()->inGroup($group)->create()],
                array_keys(['finance-team' => 'treasurer', 'admin-team' => 'secretary', 'bookkeepers' => 'bookkeeper', 'convenors' => 'convenor', 'residents' => 'neighbour', 'house-sitters' => 'house_sitter', 'auditors' => 'auditor'])),
            ['former_resident', Contact::factory()->leavingUser()->create()],
            ['none', Contact::factory()->withoutLogin()->create(['email' => 'none@example.test'])],
        ];
        foreach ($people as [$who, $user]) {
            $level = ['finance-team' => 'treasurer', 'admin-team' => 'secretary', 'bookkeepers' => 'bookkeeper', 'convenors' => 'convenor', 'residents' => 'neighbour', 'house-sitters' => 'house_sitter', 'auditors' => 'auditor'][$who] ?? $who;

            expect(Gate::forUser($user)->allows($gate))
                ->toBe(in_array($level, $allowed, true), "$gate for {$level}");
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
