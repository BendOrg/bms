<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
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

it('records a managing agent for a tenant and changes it later, audited', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $household = Household::factory()->create();
    $person = Contact::factory()->create();

    $this->post("/register/households/{$household->id}/move-in", [
        'contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => now()->timezone('Australia/Sydney')->toDateString(), 'managing_agent' => 'Bellingen Realty',
    ])->assertSessionHasNoErrors();
    $stay = Occupancy::query()->where('household_id', $household->id)->firstOrFail();
    expect($stay->managing_agent)->toBe('Bellingen Realty');

    $this->post("/register/occupancies/{$stay->id}/managing-agent", ['managing_agent' => 'Other Realty'])
        ->assertRedirect("/register/lots/{$household->lot_id}");
    expect($stay->fresh()->managing_agent)->toBe('Other Realty')
        ->and(AuditEntry::query()->latest('id')->first()->summary)->toBe("Managing agent changed for stay #{$stay->id}");
});

it('refuses a managing agent for other roles', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $household = Household::factory()->create();
    $person = Contact::factory()->create();

    $this->from("/register/households/{$household->id}/move-in")
        ->post("/register/households/{$household->id}/move-in", [
            'contact_id' => $person->id, 'role' => 'family', 'moved_in' => now()->timezone('Australia/Sydney')->toDateString(), 'managing_agent' => 'Some Agents',
        ])->assertSessionHasErrors('managing_agent');
    expect(Occupancy::query()->where('household_id', $household->id)->exists())->toBeFalse();

    $family = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'family']);
    $this->post("/register/occupancies/{$family->id}/managing-agent", ['managing_agent' => 'Some Agents'])->assertNotFound();
});

it('shows the agent text to an auditor without a form to change it', function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());
    $lot = Lot::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'agent' => 'Smith & Co, 4 Main St']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'managing_agent' => 'Bellingen Realty']);

    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Smith &amp; Co, 4 Main St', false)->assertSee('Bellingen Realty')
        ->assertDontSee('/agent"', false)->assertDontSee('/managing-agent"', false);
});

it('gives an editor forms to change both agents', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create();
    $owner = LotOwner::factory()->create(['lot_id' => $lot->id]);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    $stay = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant']);

    $this->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee("/register/lot-owners/{$owner->id}/agent", false)
        ->assertSee("/register/occupancies/{$stay->id}/managing-agent", false);
});

it('shows the managing agent field only for the tenant role, on the form and when the role changes', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $household = Household::factory()->create();

    // The form starts on tenant, so it has the field; after a refused post with another role it does not.
    $this->get("/register/households/{$household->id}/move-in")->assertOk()->assertSee('name="managing_agent"', false);
    $this->withSession(['_old_input' => ['role' => 'family']])->get("/register/households/{$household->id}/move-in")
        ->assertOk()->assertDontSee('name="managing_agent"', false);
    $this->withSession(['_old_input' => ['role' => 'tenant']])->get("/register/households/{$household->id}/move-in")
        ->assertOk()->assertSee('name="managing_agent"', false);

    // Choosing a role swaps the field in or out beside the role help.
    $this->get('/register/role-help?role=tenant')->assertOk()->assertSee('id="managing-agent"', false)->assertSee('name="managing_agent"', false);
    $this->get('/register/role-help?role=family')->assertOk()->assertSee('id="managing-agent"', false)->assertDontSee('name="managing_agent"', false);
});

it('keeps a typed managing agent when the role help is swapped in', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());

    $this->get('/register/role-help?'.http_build_query(['role' => 'tenant', 'managing_agent' => 'Fox & Co <b>']))
        ->assertOk()->assertSee('Fox &amp; Co &lt;b&gt;', false)->assertDontSee('<b>', false);

    $household = Household::factory()->create();
    $this->get("/register/households/{$household->id}/move-in")->assertOk()
        ->assertSee("hx-include=\"[name='moved_in'],[name='managing_agent']\"", false)
        ->assertSee("hx-include=\"[name='role'],[name='managing_agent']\"", false);
});

it('does not show agent text to a resident who lives on the lot, but shows it to an officer', function () {
    $lot = Lot::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'agent' => 'Smith Agents Pty']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'managing_agent' => 'Bellingen Realty']);
    $resident = Contact::factory()->inGroup('residents')->create();
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $resident->id, 'role' => 'family']);

    $this->actingAs($resident)->get("/register/lots/{$lot->id}")->assertOk()
        ->assertDontSee('Smith Agents Pty')->assertDontSee('Bellingen Realty');

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Smith Agents Pty')->assertSee('Bellingen Realty');
});

it('refuses an agent change on an ended ownership, an ended stay or a withdrawn one', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $ended = LotOwner::factory()->create(['owned_to' => '2020-01-01', 'agent' => 'Keep']);
    $this->post("/register/lot-owners/{$ended->id}/agent", ['agent' => 'Changed'])->assertNotFound();
    expect($ended->fresh()->agent)->toBe('Keep');

    $gone = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2019-01-01', 'moved_out' => '2020-01-01', 'managing_agent' => 'Keep']);
    $this->post("/register/occupancies/{$gone->id}/managing-agent", ['managing_agent' => 'Changed'])->assertNotFound();
    expect($gone->fresh()->managing_agent)->toBe('Keep');
});
