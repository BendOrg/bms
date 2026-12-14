<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\Moves;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
});

it('records an agent when an owner is added and changes it later, audited', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create();
    $person = Contact::factory()->create();

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'add', 'owner_kind' => 'existing', 'contact_id' => $person->id, 'owned_from' => '2025-01-01', 'agent' => '  Smith & Co, 4 Main St ',
    ])->assertRedirect("/register/lots/{$lot->id}");
    $owner = LotOwner::query()->where('lot_id', $lot->id)->firstOrFail();
    expect($owner->agent)->toBe('Smith & Co, 4 Main St');

    $this->post("/register/lot-owners/{$owner->id}/agent", ['agent' => 'New Agents, 1 High St'])
        ->assertRedirect("/register/lots/{$lot->id}")->assertSessionHas('status');
    expect($owner->fresh()->agent)->toBe('New Agents, 1 High St');
    $entry = AuditEntry::query()->latest('id')->first();
    expect($entry->summary)->toBe("Agent changed for lot owner #{$owner->id}");

    $this->post("/register/lot-owners/{$owner->id}/agent", ['agent' => ''])->assertRedirect();
    expect($owner->fresh()->agent)->toBeNull();
});

it('refuses an agent change to someone who may not edit the register', function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());
    $owner = LotOwner::factory()->create(['agent' => 'Keep Me']);

    $this->post("/register/lot-owners/{$owner->id}/agent", ['agent' => 'Changed'])->assertForbidden();
    expect($owner->fresh()->agent)->toBe('Keep Me');
});

it('has no managing agent route for a stay any more', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $stay = Occupancy::factory()->create(['role' => 'tenant']);

    $this->post("/register/occupancies/{$stay->id}/managing-agent", ['managing_agent' => 'Other Realty'])->assertNotFound();
});

it('shows the agent text to an auditor without a form to change it', function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());
    $lot = Lot::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'agent' => 'Smith & Co, 4 Main St']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant']);
    app(Moves::class)->recordHouseholdAgent($household, 'Bellingen Realty', '2026-01-01');

    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Smith &amp; Co, 4 Main St', false)->assertSee('Bellingen Realty')
        ->assertDontSee('/agent"', false)->assertDontSee('/managing-agent"', false)->assertDontSee('/withdraw', false);
});

it('gives an editor forms to change both agents', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create();
    $owner = LotOwner::factory()->create(['lot_id' => $lot->id]);
    $household = Household::factory()->create(['lot_id' => $lot->id]);

    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee("/register/lot-owners/{$owner->id}/agent", false)
        ->assertSee("/register/households/{$household->id}/managing-agent", false);
});

it('offers the household agent on move-in, and the role help no longer carries an agent field', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $household = Household::factory()->create();

    $this->get("/register/households/{$household->id}/move-in")->assertOk()
        ->assertSee('Managing agent for this household (optional)')->assertSee('name="household_agent"', false)
        ->assertDontSee('name="managing_agent"', false);
    $this->get('/register/role-help?role=tenant')->assertOk()->assertDontSee('managing-agent', false)->assertDontSee('name="managing_agent"', false);

    app(Moves::class)->recordHouseholdAgent($household, 'Bellingen Realty', '2020-01-01');
    $this->get("/register/households/{$household->id}/move-in")->assertOk()->assertDontSee('name="household_agent"', false);
});

it('does not show agent text to a resident who lives on the lot, but shows it to an officer', function () {
    $lot = Lot::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'agent' => 'Smith Agents Pty']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant']);
    app(Moves::class)->recordHouseholdAgent($household, 'Bellingen Realty', '2020-01-01');
    $resident = Contact::factory()->inGroup('residents')->create();
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $resident->id, 'role' => 'family']);

    $this->actingAs($resident)->get("/register/lots/{$lot->id}")->assertOk()
        ->assertDontSee('Smith Agents Pty')->assertDontSee('Bellingen Realty');

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Smith Agents Pty')->assertSee('Bellingen Realty');
});

it('refuses an agent change on an ended ownership', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $ended = LotOwner::factory()->create(['owned_to' => '2020-01-01', 'agent' => 'Keep']);
    $this->post("/register/lot-owners/{$ended->id}/agent", ['agent' => 'Changed'])->assertNotFound();
    expect($ended->fresh()->agent)->toBe('Keep');
});
