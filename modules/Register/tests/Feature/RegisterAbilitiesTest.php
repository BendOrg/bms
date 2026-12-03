<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AccessLevel;
use Modules\Register\Models\Person;

uses(RefreshDatabase::class);

$matrix = [
    'view-register' => ['treasurer', 'bookkeeper', 'secretary', 'convenor', 'auditor'],
    'edit-register' => ['treasurer', 'secretary'],
    'view-contacts' => ['treasurer', 'bookkeeper', 'secretary', 'auditor'],
    'final-accounts' => ['treasurer', 'bookkeeper', 'auditor'],
    'view-birthdates' => ['treasurer', 'bookkeeper', 'secretary', 'auditor'],
];

it('gives each gate to exactly the levels the ruling names', function () use ($matrix) {
    foreach ($matrix as $gate => $allowed) {
        foreach (AccessLevel::cases() as $level) {
            $user = User::factory()->level($level)->create();

            expect(Gate::forUser($user)->allows($gate))
                ->toBe(in_array($level->value, $allowed, true), "$gate for {$level->value}");
        }
    }
});

it('lets anyone see their own person, and the roll viewers see everyone', function () {
    $neighbour = User::factory()->level(AccessLevel::Neighbour)->create();
    $own = Person::factory()->create(['user_id' => $neighbour->id]);
    $other = Person::factory()->create();
    $secretary = User::factory()->level(AccessLevel::Secretary)->create();
    $sitter = User::factory()->level(AccessLevel::HouseSitter)->create();

    expect(Gate::forUser($neighbour)->allows('see-person', $own))->toBeTrue()
        ->and(Gate::forUser($neighbour)->allows('see-person', $other))->toBeFalse()
        ->and(Gate::forUser($sitter)->allows('see-person', $other))->toBeFalse()
        ->and(Gate::forUser($secretary)->allows('see-person', $other))->toBeTrue();
});
