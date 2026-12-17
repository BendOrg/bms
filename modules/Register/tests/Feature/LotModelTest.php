<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;

it('refuses a lot owner with no contact', function () {
    LotOwner::factory()->create(['contact_id' => null]);
})->throws(QueryException::class);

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
    Lot::class,
    LotOwner::class,
    Household::class,
    Occupancy::class,
    ElectricityAgreement::class,
    PolicySignature::class,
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
    $user = Contact::factory()->inGroup('residents')->create();
    $me = $user;
    $child = Contact::factory()->caredForBy($me)->create();
    $stranger = Contact::factory()->create();
    $mine = Lot::factory()->create();
    $other = Lot::factory()->create();
    Occupancy::factory()->create(['contact_id' => $me->id, 'household_id' => Household::factory()->create(['lot_id' => $mine->id])->id, 'moved_in' => '2020-01-01']);

    $gate = Gate::forUser($user);

    expect($gate->allows('see-lot', $mine))->toBeTrue()
        ->and($gate->allows('see-lot', $other))->toBeFalse()
        ->and($gate->allows('see-person', $child))->toBeTrue()
        ->and($gate->allows('see-person', $stranger))->toBeFalse();

    $secretary = Contact::factory()->inGroup('admin-team')->create();
    expect(Gate::forUser($secretary)->allows('see-lot', $other))->toBeTrue();
});

it('tells whether a stay has ended, is still to come or is lived in on a day (#220)', function () {
    $stay = Occupancy::factory()->make(['moved_in' => '2026-05-01', 'moved_out' => '2026-06-01']);
    $open = Occupancy::factory()->make(['moved_in' => '2026-05-01', 'moved_out' => null]);

    expect($stay->hasMovedOutBy('2026-05-31'))->toBeFalse()
        ->and($stay->hasMovedOutBy('2026-06-01'))->toBeTrue()
        ->and($open->hasMovedOutBy('2099-01-01'))->toBeFalse()
        ->and($stay->movesInAfter('2026-04-30'))->toBeTrue()
        ->and($stay->movesInAfter('2026-05-01'))->toBeFalse()
        ->and($stay->isLivingOn('2026-04-30'))->toBeFalse()
        ->and($stay->isLivingOn('2026-05-01'))->toBeTrue()
        ->and($stay->isLivingOn('2026-05-31'))->toBeTrue()
        ->and($stay->isLivingOn('2026-06-01'))->toBeFalse()
        ->and($open->isLivingOn('2099-01-01'))->toBeTrue();
});
