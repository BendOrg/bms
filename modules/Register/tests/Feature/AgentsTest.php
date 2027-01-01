<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\Moves;
use Tests\Support\PolicyFixture;

beforeEach(function () {
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
});

/** An organisation contact, linked to a made-up household so it is on the agency list. */
function agtAgency(string $name, string $address = '4 Main St'): Contact
{
    $agency = Contact::factory()->organisation($name)->create(['first_name' => '', 'last_name' => '', 'address_for_service' => $address]);
    app(Moves::class)->recordHouseholdAgent(Household::factory()->create(), $agency, '2020-01-01');

    return $agency;
}

it('records an agent when an owner is added and changes it later, audited', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create();
    $person = Contact::factory()->create();
    $smith = agtAgency('Smith & Co');
    $newAgents = agtAgency('New Agents', '1 High St');

    $this->get("/register/lots/{$lot->id}/owners")->assertOk()->assertSee('name="agency"', false)->assertSee('Smith &amp; Co', false);
    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'add', 'owner_kind' => 'existing', 'contact_id' => $person->id, 'owned_from' => '2025-01-01', 'agency' => (string) $smith->id,
    ])->assertRedirect("/register/lots/{$lot->id}");
    $owner = LotOwner::query()->where('lot_id', $lot->id)->firstOrFail();
    expect($owner->agency->organisation_name)->toBe('Smith & Co');

    $this->post("/register/lot-owners/{$owner->id}/agent", ['agency' => (string) $newAgents->id])
        ->assertRedirect("/register/lots/{$lot->id}")->assertSessionHas('status');
    expect($owner->fresh()->agent_contact_id)->toBe($newAgents->id);
    $entry = AuditEntry::query()->latest('id')->first();
    expect($entry->summary)->toBe("Agent changed for lot owner #{$owner->id}");

    $this->post("/register/lot-owners/{$owner->id}/agent", ['agency' => ''])->assertRedirect();
    expect($owner->fresh()->agent_contact_id)->toBeNull();
});

it('adds a new agency as an owner\'s agent', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $owner = LotOwner::factory()->create();

    $this->post("/register/lot-owners/{$owner->id}/agent", ['agency' => 'new', 'agency_name' => 'Fresh Realty'])
        ->assertSessionHasErrors(['agency_service_address' => "Give the agency's service address."]);
    $this->post("/register/lot-owners/{$owner->id}/agent", [
        'agency' => 'new', 'agency_name' => ' Fresh Realty ', 'agency_first_name' => 'Jo', 'agency_last_name' => 'Smith',
        'agency_service_address' => '5 Side St', 'agency_phone' => '0400 000 000', 'agency_email' => 'Jo@Example.TEST',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $agency = $owner->fresh()->agency;
    expect($agency->organisation_name)->toBe('Fresh Realty')->and($agency->name)->toBe('Fresh Realty (Jo Smith)')
        ->and($agency->email)->toBe('jo@example.test')->and($agency->hasLogin())->toBeFalse();
});

it('refuses an agent change to someone who may not edit the register', function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());
    $keep = agtAgency('Keep Me');
    $owner = LotOwner::factory()->create(['agent_contact_id' => $keep->id]);

    $this->post("/register/lot-owners/{$owner->id}/agent", ['agency' => ''])->assertForbidden();
    expect($owner->fresh()->agent_contact_id)->toBe($keep->id);
});

it('has no managing agent route for a stay any more', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $stay = Occupancy::factory()->create(['role' => 'tenant']);

    $this->post("/register/occupancies/{$stay->id}/managing-agent", ['managing_agent' => 'Other Realty'])->assertNotFound();
});

it('shows the agents to an auditor without a form to change them', function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());
    $lot = Lot::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'agent_contact_id' => agtAgency('Smith & Co')->id]);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant']);
    app(Moves::class)->recordHouseholdAgent($household, agtAgency('Bellingen Realty', '2 Hyde St'), '2026-01-01');

    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSeeTextInOrder(['Agent', 'Smith & Co, 4 Main St', 'Managing agent', 'Bellingen Realty, 2 Hyde St'])
        ->assertDontSee('/agent"', false)->assertDontSee('/managing-agent"', false)->assertDontSee('/withdraw', false);
});

it('gives an editor pop-ups to change both agents', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create();
    $owner = LotOwner::factory()->create(['lot_id' => $lot->id]);
    $household = Household::factory()->create(['lot_id' => $lot->id]);

    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('data-dialog-open="owner-agent-'.$owner->id.'"', false)
        ->assertSee("/register/lot-owners/{$owner->id}/agent", false)
        ->assertSee('data-dialog-open="household-agent-'.$household->id.'"', false)
        ->assertSee("/register/households/{$household->id}/managing-agent", false);
});

it('offers the listed agencies on move-in, and the role help no longer carries an agent field', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $household = Household::factory()->create();
    $agency = agtAgency('Bellingen Realty');

    $this->get("/register/households/{$household->id}/move-in")->assertOk()
        ->assertSee('Managing agent for this household (optional)')->assertSee('name="household_agency"', false)
        ->assertSee('Bellingen Realty')->assertDontSee('name="managing_agent"', false);
    $this->get('/register/role-help?role=tenant')->assertOk()->assertDontSee('managing-agent', false)->assertDontSee('name="managing_agent"', false);

    app(Moves::class)->recordHouseholdAgent($household, $agency, '2020-01-01');
    $this->get("/register/households/{$household->id}/move-in")->assertOk()->assertDontSee('name="household_agency"', false);
});

it('does not show agents to a resident who lives on the lot, but shows them to an officer', function () {
    $lot = Lot::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'agent_contact_id' => agtAgency('Smith Agents Pty')->id]);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant']);
    app(Moves::class)->recordHouseholdAgent($household, agtAgency('Bellingen Realty'), '2020-01-01');
    $resident = Contact::factory()->inGroup('residents')->create();
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $resident->id, 'role' => 'family']);

    $this->actingAs($resident)->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()
        ->assertDontSee('Smith Agents Pty')->assertDontSee('Bellingen Realty');

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Smith Agents Pty')->assertSee('Bellingen Realty');
});

it('refuses an agent change on an ended ownership', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $keep = agtAgency('Keep');
    $ended = LotOwner::factory()->create(['owned_to' => '2020-01-01', 'agent_contact_id' => $keep->id]);
    $this->post("/register/lot-owners/{$ended->id}/agent", ['agency' => ''])->assertNotFound();
    expect($ended->fresh()->agent_contact_id)->toBe($keep->id);
});

it('lists the agency\'s current links on its contact page', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00', 'Australia/Sydney'));
    $agency = Contact::factory()->organisation('Bellingen Realty')->create();
    $lot = Lot::factory()->create(['lot_no' => '7']);
    $owner = LotOwner::factory()->create(['lot_id' => $lot->id, 'agent_contact_id' => $agency->id]);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 7']);
    app(Moves::class)->recordHouseholdAgent($household, $agency, '2027-01-01');
    $later = Household::factory()->create(['label' => 'House 9']);
    app(Moves::class)->recordHouseholdAgent($later, $agency, '2027-06-01');

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get("/contacts/{$agency->id}")->assertOk()
        ->assertSee('id="agent-for"', false)->assertSee('Agent for')
        ->assertSee('agent of '.$owner->contact->name)->assertSee('managing agent since 1 Jan 2027')->assertSee('managing agent from 1 Jun 2027');

    $plain = Contact::factory()->organisation('Unlinked Pty')->create();
    $this->get("/contacts/{$plain->id}")->assertOk()->assertDontSee('id="agent-for"', false);
});
