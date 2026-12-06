<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Organisation;
use Modules\Register\Models\Person;

uses(RefreshDatabase::class);

it('refuses a lot owner with both a person and an organisation', function () {
    LotOwner::factory()->create([
        'person_id' => Person::factory()->create()->id,
        'organisation_id' => Organisation::factory()->create()->id,
    ]);
})->throws(InvalidArgumentException::class);

it('refuses a lot owner with neither a person nor an organisation', function () {
    LotOwner::factory()->create(['person_id' => null, 'organisation_id' => null]);
})->throws(InvalidArgumentException::class);

it('refuses to change a lot owner into having both', function () {
    $owner = LotOwner::factory()->create();
    $owner->organisation_id = Organisation::factory()->create()->id;
    $owner->save();
})->throws(InvalidArgumentException::class);

it('refuses an ownership that ends before it starts', function () {
    LotOwner::factory()->create(['owned_from' => '2026-05-01', 'owned_to' => '2026-04-30']);
})->throws(InvalidArgumentException::class);

it('refuses a move-out before the move-in', function () {
    Occupancy::factory()->create(['moved_in' => '2026-05-01', 'moved_out' => '2026-04-30']);
})->throws(InvalidArgumentException::class);

it('writes an audit entry for each model and refuses deletes', function (string $class) {
    $model = $class::factory()->create();

    expect(AuditEntry::where('module', 'register')->where('subject_id', $model->id)->count())->toBeGreaterThan(0);
    expect(fn () => $model->delete())->toThrow(LogicException::class);
})->with([
    Organisation::class,
    Lot::class,
    LotOwner::class,
    Household::class,
    Occupancy::class,
    ElectricityAgreement::class,
]);

it('withdraws an occupancy and hides it from current()', function () {
    $occupancy = Occupancy::factory()->create();
    $occupancy->withdraw('Entered by mistake');

    expect(Occupancy::current()->count())->toBe(0);
});

it('knows the occupancy roles', function () {
    expect(array_keys(Occupancy::ROLES))->toBe(['owner', 'tenant', 'family', 'visitor', 'house_sitter', 'other'])
        ->and(Occupancy::ROLES['family'])->toBe('Family or partner')
        ->and(Occupancy::ROLES['house_sitter'])->toBe('House-sitter')
        ->and(Occupancy::TEMPORARY)->toBe(['visitor', 'house_sitter']);
});

it('lets a neighbour see their own lots and the people they look after, and no others', function () {
    $user = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $me = Person::factory()->create(['user_id' => $user->id, 'details_confirmed_at' => now()]);
    $child = Person::factory()->create(['carer_person_id' => $me->id]);
    $stranger = Person::factory()->create();
    $mine = Lot::factory()->create();
    $other = Lot::factory()->create();
    Occupancy::factory()->create(['person_id' => $me->id, 'household_id' => Household::factory()->create(['lot_id' => $mine->id])->id, 'moved_in' => '2020-01-01']);

    $gate = Gate::forUser($user);

    expect($gate->allows('see-lot', $mine))->toBeTrue()
        ->and($gate->allows('see-lot', $other))->toBeFalse()
        ->and($gate->allows('see-person', $child))->toBeTrue()
        ->and($gate->allows('see-person', $stranger))->toBeFalse();

    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();
    expect(Gate::forUser($secretary)->allows('see-lot', $other))->toBeTrue();
});
