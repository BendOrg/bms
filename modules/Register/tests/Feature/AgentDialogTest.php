<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Occupancy\Moves;
use Tests\Support\PolicyFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00', 'Australia/Sydney'));
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
    $this->lot = Lot::factory()->create();
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
    $this->owner = Contact::factory()->inGroup('residents')->create();
    $this->ownership = LotOwner::factory()->create(['lot_id' => $this->lot->id, 'contact_id' => $this->owner->id, 'owned_from' => '2020-01-01']);
});

/** An agency of that name, linked as the agent of an ownership on another lot, so it is on the list. */
function adListed(string $name, array $over = []): Contact
{
    $agency = Contact::factory()->organisation($name)->create($over + ['first_name' => '', 'last_name' => '', 'address_for_service' => '2 Hyde St']);
    $elsewhere = LotOwner::factory()->create();
    $elsewhere->agent_contact_id = $agency->id;
    $elsewhere->save();

    return $agency;
}

it('offers the agency list and New agency in the household pop-up', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    adListed('Bellingen Realty', ['first_name' => 'Jo', 'last_name' => 'Smith']);
    adListed('Apple Agents');

    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertSee('<dialog', false)
        ->assertSee('Add a managing agent')->assertSee('Add an agent')
        ->assertSee('>Bellingen Realty (Jo Smith)</option>', false)
        ->assertSee('>Apple Agents</option>', false)
        ->assertSee('<option value="new"', false)
        ->assertSee('Agency name')->assertSee('Contact first name')->assertSee('Contact last name')
        ->assertSee('Service address')->assertSee('Phone')->assertSee('Email')
        ->assertSee("/register/households/{$this->household->id}/managing-agent", false)
        ->assertSee("/register/lot-owners/{$this->ownership->id}/agent", false)
        ->assertDontSee('data-open-on-load', false);
});

it('reopens the pop-up with the errors after a refused save', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $dialog = "household-agent-{$this->household->id}";

    $response = $this->followingRedirects()->from("/register/lots/{$this->lot->id}")
        ->post("/register/households/{$this->household->id}/managing-agent", [
            'dialog' => $dialog, 'agency' => 'new', 'agency_name' => '',
            'agency_service_address' => '9 Typed Street', 'applies_from' => '2027-03-01',
        ])->assertOk();

    $response->assertSee("id=\"{$dialog}\" data-open-on-load", false)
        ->assertSee("Give the agency's name.")
        ->assertSee('value="9 Typed Street"', false);
    expect(substr_count($response->getContent(), 'data-open-on-load'))->toBe(1);
});

it('shows Edit details to an owner only for an agency only their lot uses', function () {
    $mine = adListed('Mine Realty');
    $shared = adListed('Shared Agents');
    // Mine Realty: this household's managing agent, and no other current link (its ownership elsewhere has ended).
    LotOwner::query()->where('agent_contact_id', $mine->id)->sole()->forceFill(['owned_to' => '2026-01-01'])->save();
    app(Moves::class)->recordHouseholdAgent($this->household, $mine, '2027-01-01');
    // Shared Agents: the agent of this ownership, and of an ownership on another lot.
    $this->ownership->agent_contact_id = $shared->id;
    $this->ownership->save();

    $this->actingAs($this->owner);
    $lots = "/my-lots/{$this->lot->id}";
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertSee("{$lots}/households/{$this->household->id}/managing-agent", false)
        ->assertSee("{$lots}/lot-owners/{$this->ownership->id}/agent", false)
        ->assertSee('Change the managing agent')->assertSee('Change the agent')
        ->assertSee("{$lots}/agencies/{$mine->id}", false)
        ->assertSee('Other lots or owners use this agency. Ask whoever keeps the register to change its details.')
        ->assertDontSee("{$lots}/agencies/{$shared->id}", false);
});

it('gives an officer Edit details for every current agency, back to the lot', function () {
    $agency = adListed('Shared Agents');
    $this->ownership->agent_contact_id = $agency->id;
    $this->ownership->save();
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());

    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertSee("/register/agencies/{$agency->id}", false)
        ->assertSee('name="lot" value="'.$this->lot->id.'"', false)
        ->assertDontSee('Other lots or owners use this agency.');
});

it('offers no Edit details for an agency off the list, and names it above the pop-up\'s select', function () {
    $gone = adListed('Gone Realty');
    $this->ownership->agent_contact_id = $gone->id;
    $this->ownership->save();
    app(Moves::class)->recordHouseholdAgent($this->household, $gone, '2027-01-01');
    $gone->withdraw('Closed down');
    $current = 'Now: Gone Realty. It is no longer on the list: choose an agency, or No agent.';

    foreach ([Contact::factory()->inGroup('admin-team')->create(), $this->owner] as $user) {
        $this->actingAs($user);
        $page = $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
            ->assertSeeTextInOrder(['Agent', 'Gone Realty', 'Managing agent', 'Gone Realty'])
            ->assertDontSee("/agencies/{$gone->id}", false)
            ->assertDontSee('Other lots or owners use this agency.')
            ->assertSee('<option value="unlisted" selected', false);
        expect(substr_count($page->getContent(), $current))->toBe(2);
    }

    // With no agency now, the select starts at No agent and names nobody.
    $this->ownership->agent_contact_id = null;
    $this->ownership->save();
    app(Moves::class)->recordHouseholdAgent($this->household, null, '2027-02-01');
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertDontSee('Now: Gone Realty')->assertDontSee('value="unlisted"', false);
});

it('refuses a save that leaves the off-list placeholder chosen', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $this->post("/register/lot-owners/{$this->ownership->id}/agent", ['agency' => 'unlisted'])
        ->assertSessionHasErrors(['agency' => 'Choose an agency from the list.']);
});

it('offers listed agencies on both move-in forms when the household has none', function () {
    adListed('Bellingen Realty');
    $hint = 'A new agency? Add it on the lot page after the move-in.';

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $this->get("/register/households/{$this->household->id}/move-in")->assertOk()
        ->assertSee('name="household_agency"', false)->assertSee('<option value="">None</option>', false)
        ->assertSee('>Bellingen Realty</option>', false)->assertSee($hint);

    $this->actingAs($this->owner);
    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'sam@example.test'])->assertOk()
        ->assertSee('name="household_agency"', false)->assertSee('<option value="">None</option>', false)
        ->assertSee('>Bellingen Realty</option>', false)->assertSee($hint);

    app(Moves::class)->recordHouseholdAgent($this->household, adListed('Other Realty'), '2027-01-01');

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $this->get("/register/households/{$this->household->id}/move-in")->assertOk()->assertDontSee('name="household_agency"', false);
    $this->actingAs($this->owner);
    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'sam@example.test'])->assertOk()
        ->assertDontSee('name="household_agency"', false);
});

it('offers only listed agencies on the new-owner form', function () {
    adListed('Bellingen Realty');
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());

    $this->get("/register/lots/{$this->lot->id}/owners")->assertOk()
        ->assertSee('name="agency"', false)->assertSee('>Bellingen Realty</option>', false)
        ->assertDontSee('<option value="new"', false);
});

it('lets an officer edit only a listed agency through the agency route', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $owningOrg = Contact::factory()->organisation('Lot Owning Co-op')->create(['address_for_service' => '1 Main St']);
    LotOwner::factory()->create(['contact_id' => $owningOrg->id]);
    $fields = ['agency_name' => 'Renamed', 'agency_service_address' => '5 Other St'];

    $this->post("/register/agencies/{$owningOrg->id}", $fields)->assertNotFound();
    expect($owningOrg->fresh()->organisation_name)->toBe('Lot Owning Co-op');

    $listed = adListed('Bellingen Realty');
    $this->post("/register/agencies/{$listed->id}", $fields + ['lot' => $this->lot->id])
        ->assertRedirect("/register/lots/{$this->lot->id}");
    expect($listed->fresh()->organisation_name)->toBe('Renamed');
});

it('links the agent lines to the agency for those who may see it', function () {
    $agency = adListed('Linked Realty');
    $this->ownership->agent_contact_id = $agency->id;
    $this->ownership->save();
    app(Moves::class)->recordHouseholdAgent($this->household, $agency, '2027-02-01');
    $link = '<a href="/contacts/'.$agency->id.'"';

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $page = $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()->getContent();
    expect(substr_count($page, $link))->toBe(2);

    // An owner who may not open the agency's contact page sees the same line as plain text.
    $this->actingAs($this->owner);
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertSeeTextInOrder(['Agent', 'Linked Realty, 2 Hyde St'])
        ->assertDontSee($link, false);
});
