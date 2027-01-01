<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;

// Withdrawing a lot or household added by mistake (#186). Community groups are the Groups module's (#365).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
});

function gwOfficer(string $group = 'admin-team'): Contact
{
    return Contact::factory()->inGroup($group)->create(['details_confirmed_at' => now()]);
}

function gwAudits(string $type, string $action): int
{
    return AuditEntry::query()->where('subject_type', $type)->where('action', $action)->count();
}

// Households and lots

function gwLot(string $no = 'L5'): array
{
    $lot = Lot::factory()->create(['lot_no' => $no]);
    $first = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5a']);

    return [$lot, $first];
}

it('withdraws a household added by mistake, with a reason, and frees its label', function () {
    [$lot, $first] = gwLot();
    $mistake = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5b']);
    $this->actingAs(gwOfficer());

    $this->get("/register/households/{$mistake->id}/edit")->assertOk()->assertSee('Withdraw this household');
    $this->post("/register/households/{$mistake->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/register/households/{$mistake->id}/withdraw", ['reason' => 'Typed twice'])->assertRedirect("/register/lots/{$lot->id}");

    expect($mistake->fresh()->withdrawn_at)->not->toBeNull()->and($mistake->fresh()->withdrawal_reason)->toBe('Typed twice')
        ->and(gwAudits(Household::class, 'withdraw'))->toBe(1);
    $this->post("/register/lots/{$lot->id}/households", ['label' => '5b'])->assertSessionHasNoErrors();
});

it('refuses to withdraw a household while anything hangs off it, or the lot\'s only one', function (string $what) {
    [$lot, $first] = gwLot();
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5b']);
    match ($what) {
        'a past stay' => Occupancy::factory()->create(['household_id' => $household->id, 'moved_in' => '2020-01-01', 'moved_out' => '2021-01-01']),
        'a current stay' => Occupancy::factory()->create(['household_id' => $household->id]),
        'a managing agent' => tap((new HouseholdAgent)->forceFill(['household_id' => $household->id, 'applies_from' => '2027-01-01']))->save(),
        'an info pack date' => ElectricityAgreement::factory()->create(['household_id' => $household->id]),
        'a signature' => PolicySignature::factory()->create(['household_id' => $household->id]),
        'the only household' => $first->withdraw('Made-up'),
    };

    $this->actingAs(gwOfficer())->get("/register/households/{$household->id}/edit")->assertOk()->assertDontSee("/register/households/{$household->id}/withdraw", false);
    $this->post("/register/households/{$household->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasErrors('reason');
    expect($household->fresh()->withdrawn_at)->toBeNull();
})->with(['a past stay', 'a current stay', 'a managing agent', 'an info pack date', 'a signature', 'the only household']);

it('withdraws a lot added by mistake with its households, and frees its number', function () {
    [$lot, $first] = gwLot('L5');
    $second = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5b']);
    $this->actingAs(gwOfficer());

    $this->get("/register/lots/{$lot->id}/edit")->assertOk()->assertSee('Withdraw this lot');
    $this->post("/register/lots/{$lot->id}/withdraw", ['reason' => 'Wrong number'])->assertRedirect('/register');

    expect($lot->fresh()->withdrawn_at)->not->toBeNull()
        ->and($first->fresh()->withdrawn_at)->not->toBeNull()
        ->and($second->fresh()->withdrawn_at)->not->toBeNull()
        ->and(gwAudits(Lot::class, 'withdraw'))->toBe(1)
        ->and(gwAudits(Household::class, 'withdraw'))->toBe(2);
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertNotFound();

    $this->post('/register/lots/create', ['lot_no' => 'L5', 'unit_entitlement' => '100', 'households_count' => 1, 'household_label' => '5a'])->assertSessionHasNoErrors();
    expect(Lot::current()->where('lot_no', 'L5')->count())->toBe(1);
    $this->post('/register/lots/create', ['lot_no' => 'L5', 'unit_entitlement' => '100', 'households_count' => 1, 'household_label' => '5a'])->assertSessionHasErrors('lot_no');
});

it('refuses to withdraw a lot while it has an owner or anything hangs off a household', function (string $what) {
    [$lot, $first] = gwLot();
    match ($what) {
        'an owner' => LotOwner::factory()->create(['lot_id' => $lot->id]),
        'a stay' => Occupancy::factory()->create(['household_id' => $first->id]),
    };

    $this->actingAs(gwOfficer())->post("/register/lots/{$lot->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasErrors('reason');
    expect($lot->fresh()->withdrawn_at)->toBeNull()->and($first->fresh()->withdrawn_at)->toBeNull();
})->with(['an owner', 'a stay']);

it('keeps withdrawing lots and households to whoever edits the register', function (string $who) {
    [$lot, $first] = gwLot();
    $second = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5b']);
    $this->actingAs(gwOfficer($who));

    $this->post("/register/households/{$second->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    $this->post("/register/lots/{$lot->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    expect($lot->fresh()->withdrawn_at)->toBeNull()->and($second->fresh()->withdrawn_at)->toBeNull();
})->with(['residents', 'bookkeepers', 'auditors']);
