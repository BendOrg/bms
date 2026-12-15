<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
    $this->lot = Lot::factory()->create();
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
    $this->me = Contact::factory()->inGroup('residents')->create();
});

function smStay(Contact $person, array $over = []): Occupancy
{
    return Occupancy::factory()->create($over + ['household_id' => test()->household->id, 'contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2025-01-01']);
}

it('lets a resident record their own move-out', function () {
    $stay = smStay($this->me);
    $this->actingAs($this->me);

    $this->get("/register/lots/{$this->lot->id}")->assertOk()->assertSee("/me/homes/{$stay->id}/move-out", false)->assertSee('Move out');
    $this->get("/me/homes/{$stay->id}/move-out")->assertOk();
    $this->post("/me/homes/{$stay->id}/move-out", ['moved_out' => '2027-01-19'])
        ->assertRedirect("/register/lots/{$this->lot->id}")->assertSessionHas('status');

    expect($stay->fresh()->moved_out->toDateString())->toBe('2027-01-19');
    $change = OwnerChange::query()->sole();
    expect($change->kind)->toBe('moved_self_out')
        ->and($change->owner_contact_id)->toBe($this->me->id)
        ->and($change->occupancy_id)->toBe($stay->id)
        ->and($change->contact_id)->toBe($this->me->id);
});

it('raises a final account and moves the bills tick', function () {
    $mine = smStay($this->me, ['receives_bills' => true]);
    $other = smStay(Contact::factory()->create(), ['moved_in' => '2025-06-01']);
    expect($mine->fresh()->receives_bills)->toBeTrue();

    $this->actingAs($this->me);
    $this->post("/me/homes/{$mine->id}/move-out", ['moved_out' => '2027-01-19'])->assertRedirect();

    expect($other->fresh()->receives_bills)->toBeTrue()
        ->and(FinalAccount::query()->where('occupancy_id', $mine->id)->exists())->toBeTrue();
});

it('refuses someone else\'s stay', function () {
    $stay = smStay(Contact::factory()->inGroup('residents')->create());
    $this->actingAs($this->me);
    $this->get("/me/homes/{$stay->id}/move-out")->assertForbidden();
    $this->post("/me/homes/{$stay->id}/move-out", ['moved_out' => '2027-01-19'])->assertForbidden();
    expect(OwnerChange::query()->exists())->toBeFalse();
});

it('refuses a visit', function () {
    $visit = smStay($this->me, ['role' => 'visitor', 'expected_until' => '2027-02-01']);
    $this->actingAs($this->me);
    $this->get("/me/homes/{$visit->id}/move-out")->assertForbidden();
    $this->post("/me/homes/{$visit->id}/move-out", ['moved_out' => '2027-01-19'])->assertForbidden();
    $this->get("/register/lots/{$this->lot->id}")->assertOk()->assertDontSee("/me/homes/{$visit->id}/move-out", false);
});

it('refuses a leaving user', function () {
    $leaver = Contact::factory()->leavingUser()->create();
    $stay = smStay($leaver);
    $this->actingAs($leaver);
    $this->get("/me/homes/{$stay->id}/move-out")->assertForbidden();
    $this->post("/me/homes/{$stay->id}/move-out", ['moved_out' => '2027-01-19'])->assertForbidden();
});

it('refuses without the ability', function () {
    $nobody = Contact::factory()->inGroup('auditors')->create();
    $stay = smStay($nobody);
    $this->actingAs($nobody);
    $this->get("/me/homes/{$stay->id}/move-out")->assertForbidden();
    $this->post("/me/homes/{$stay->id}/move-out", ['moved_out' => '2027-01-19'])->assertForbidden();
});

it('refuses a stay that has not started or has ended', function () {
    $future = smStay($this->me, ['moved_in' => '2027-03-01']);
    $this->actingAs($this->me);
    $this->get("/me/homes/{$future->id}/move-out")->assertNotFound();
    $me2 = Contact::factory()->inGroup('residents')->create();
    $past = smStay($me2, ['moved_in' => '2024-01-01', 'moved_out' => '2025-01-01']);
    $this->actingAs($me2);
    $this->get("/me/homes/{$past->id}/move-out")->assertNotFound();
    $this->post("/me/homes/{$past->id}/move-out", ['moved_out' => '2027-01-19'])->assertNotFound();
});
