<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\Blocker;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\Agencies;
use Modules\Register\Occupancy\Moves;
use Modules\Register\Occupancy\OwnerLookup;
use Tests\Support\PolicyFixture;

const AG_REFUSED = 'Other lots or owners use this agency. Ask whoever keeps the register to change its details.';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00', 'Australia/Sydney'));
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
    $this->lot = Lot::factory()->create();
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
    $this->owner = Contact::factory()->inGroup('residents')->create();
    LotOwner::factory()->create(['lot_id' => $this->lot->id, 'contact_id' => $this->owner->id, 'owned_from' => '2020-01-01']);
});

/** An organisation contact, not yet linked to anything. */
function agAgency(string $name, array $over = []): Contact
{
    return Contact::factory()->organisation($name)->create($over + ['address_for_service' => '2 Hyde St']);
}

/** An agency linked to a household from a date, so it is on the list. */
function agLinked(string $name, ?Household $household = null, string $from = '2027-01-01'): Contact
{
    $agency = agAgency($name);
    app(Moves::class)->recordHouseholdAgent($household ?? test()->household, $agency, $from);

    return $agency;
}

it('lists only organisations linked as an agent, by name', function () {
    agLinked('Zebra Realty');
    $byOwnership = agAgency('Apple Agents');
    $ownership = LotOwner::factory()->create();
    $ownership->agent_contact_id = $byOwnership->id;
    $ownership->save();
    agAgency('Unlinked Pty');

    expect(app(Agencies::class)->list()->pluck('organisation_name')->all())->toBe(['Apple Agents', 'Zebra Realty']);
});

it('names an organisation without a contact person by its name alone', function () {
    $agency = agAgency('Bellingen Realty', ['first_name' => '', 'last_name' => '']);

    expect($agency->name)->toBe('Bellingen Realty')
        ->and($agency->agencyLine())->toBe('Bellingen Realty, 2 Hyde St');

    $agency->first_name = 'Jo';
    $agency->last_name = 'Smith';
    expect($agency->agencyLine())->toBe('Bellingen Realty (Jo Smith), 2 Hyde St');
});

it('saves an organisation without a contact person', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $agency = agAgency('Bellingen Realty');

    $this->patch("/contacts/{$agency->id}/edit", [
        'organisation_name' => 'Bellingen Realty', 'first_name' => '', 'last_name' => '', 'address_for_service' => '3 Hyde St',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $fresh = $agency->fresh();
    expect($fresh->name)->toBe('Bellingen Realty')->and($fresh->address_for_service)->toBe('3 Hyde St');
});

it('still needs both names for an organisation that owns a lot today', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $owningOrg = agAgency('Lot Owning Co-op', ['first_name' => 'Kai', 'last_name' => 'Owner']);
    $ownership = LotOwner::factory()->create(['contact_id' => $owningOrg->id, 'owned_from' => '2020-01-01']);
    $blank = ['organisation_name' => 'Lot Owning Co-op', 'first_name' => '', 'last_name' => '', 'address_for_service' => '3 Hyde St'];

    $this->patch("/contacts/{$owningOrg->id}/edit", $blank)
        ->assertSessionHasErrors(['first_name' => 'A first name is needed.', 'last_name' => 'A last name is needed.']);
    expect($owningOrg->fresh()->first_name)->toBe('Kai');

    // Once the ownership has ended, the names are optional again.
    $ownership->owned_to = '2027-02-01';
    $ownership->save();
    $this->patch("/contacts/{$owningOrg->id}/edit", $blank)->assertSessionHasNoErrors()->assertRedirect();
    expect($owningOrg->fresh()->first_name)->toBeNull();
});

it('records a new agency as a household managing agent', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $before = Contact::query()->count();

    $this->post("/register/households/{$this->household->id}/managing-agent", [
        'agency' => 'new', 'agency_name' => 'Bellingen Realty', 'agency_service_address' => '2 Hyde St', 'applies_from' => '2027-03-01',
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect(Contact::query()->count())->toBe($before + 1)
        ->and($this->household->fresh()->agentOn('2027-03-01')->agency->organisation_name)->toBe('Bellingen Realty');
});

it('refuses an agency that is not on the list', function () {
    $this->actingAs($this->owner);
    $owningOrg = Contact::factory()->organisation('Made-up Trust')->create();
    LotOwner::factory()->create(['contact_id' => $owningOrg->id]);

    $this->post("/my-lots/{$this->lot->id}/households/{$this->household->id}/managing-agent", [
        'agency' => (string) $owningOrg->id, 'applies_from' => '2027-03-01',
    ])->assertSessionHasErrors(['agency' => 'Choose an agency from the list.']);

    expect(HouseholdAgent::query()->exists())->toBeFalse();
});

it('lets an owner edit an agency only their lot uses', function () {
    $agency = agLinked('Bellingen Realty');
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/agencies/{$agency->id}", [
        'agency_name' => 'Bellingen Realty', 'agency_service_address' => '9 New St',
    ])->assertSessionHasNoErrors()->assertRedirect("/register/lots/{$this->lot->id}");

    expect($agency->fresh()->address_for_service)->toBe('9 New St')
        ->and(OwnerChange::query()->where('kind', 'edited_agency')->where('contact_id', $agency->id)->exists())->toBeTrue();
});

it('answers 404 when the agency acts for none of the lot in the URL, even on another lot of the same owner', function () {
    $lotB = Lot::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lotB->id, 'contact_id' => $this->owner->id, 'owned_from' => '2020-01-01']);
    $agency = agLinked('Bellingen Realty', Household::factory()->create(['lot_id' => $lotB->id]));
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/agencies/{$agency->id}", [
        'agency_name' => 'Bellingen Realty', 'agency_service_address' => '9 New St',
    ])->assertNotFound();
    expect($agency->fresh()->address_for_service)->toBe('2 Hyde St')->and(OwnerChange::query()->exists())->toBeFalse();

    $this->post("/my-lots/{$lotB->id}/agencies/{$agency->id}", [
        'agency_name' => 'Bellingen Realty', 'agency_service_address' => '9 New St',
    ])->assertSessionHasNoErrors()->assertRedirect("/register/lots/{$lotB->id}");
    expect(OwnerChange::query()->where('kind', 'edited_agency')->sole()->lot_id)->toBe($lotB->id);
});

it('refuses a new or edited agency email that a person uses', function () {
    Contact::factory()->withoutLogin()->create(['first_name' => 'Pat', 'last_name' => 'Person', 'email' => 'pat@example.test']);
    Contact::factory()->organisation('Other Org')->create(['email' => 'shared@example.test']);
    $agency = agLinked('Bellingen Realty');
    $message = "This email belongs to a person in BMS. Use the agency's own email.";
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/agencies/{$agency->id}", [
        'agency_name' => 'Bellingen Realty', 'agency_service_address' => '9 New St', 'agency_email' => ' PAT@example.test ',
    ])->assertSessionHasErrors(['agency_email' => $message]);
    expect($agency->fresh()->email)->not->toBe('pat@example.test');

    $this->post("/my-lots/{$this->lot->id}/households/{$this->household->id}/managing-agent", [
        'agency' => 'new', 'agency_name' => 'New Realty', 'agency_service_address' => '1 Main St', 'agency_email' => 'pat@example.test',
        'applies_from' => '2027-03-01',
    ])->assertSessionHasErrors(['agency_email' => $message]);
    expect(Contact::query()->where('organisation_name', 'New Realty')->exists())->toBeFalse();

    // Another organisation's email is fine.
    $this->post("/my-lots/{$this->lot->id}/agencies/{$agency->id}", [
        'agency_name' => 'Bellingen Realty', 'agency_service_address' => '9 New St', 'agency_email' => 'shared@example.test',
    ])->assertSessionHasNoErrors();
    expect($agency->fresh()->email)->toBe('shared@example.test');
});

it('refuses the edit when another lot links the agency, even from a future date', function () {
    $agency = agLinked('Bellingen Realty');
    $other = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    app(Moves::class)->recordHouseholdAgent($other, $agency, '2027-03-02');
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/agencies/{$agency->id}", [
        'agency_name' => 'Bellingen Realty', 'agency_service_address' => '9 New St',
    ])->assertForbidden()->assertSee(AG_REFUSED);

    expect($agency->fresh()->address_for_service)->toBe('2 Hyde St');
});

it('ignores past links when deciding who may edit', function () {
    $agency = agLinked('Bellingen Realty');
    $other = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    app(Moves::class)->recordHouseholdAgent($other, $agency, '2026-01-01');
    app(Moves::class)->recordHouseholdAgent($other, null, '2026-06-01');
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/agencies/{$agency->id}", [
        'agency_name' => 'Bellingen Realty', 'agency_service_address' => '9 New St',
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect($agency->fresh()->address_for_service)->toBe('9 New St');
});

it('lets owners set the agent of an ownership on their lot', function () {
    $agency = agLinked('Bellingen Realty');
    $ownership = LotOwner::query()->where('contact_id', $this->owner->id)->firstOrFail();
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/lot-owners/{$ownership->id}/agent", ['agency' => (string) $agency->id])
        ->assertSessionHasNoErrors()->assertRedirect();

    expect(LotOwner::find($ownership->id)->agent_contact_id)->toBe($agency->id)
        ->and(OwnerChange::query()->where('kind', 'owner_agent')->exists())->toBeTrue();
});

it('refuses an owner setting a co-owner\'s agent, or a buyer\'s ownership entered ahead (#184)', function () {
    $agency = agLinked('Bellingen Realty');
    $coOwner = LotOwner::factory()->create(['lot_id' => $this->lot->id, 'owned_from' => '2021-01-01']);
    $buyer = LotOwner::factory()->create(['lot_id' => $this->lot->id, 'owned_from' => '2027-06-01']);
    $this->actingAs($this->owner);

    foreach ([$coOwner, $buyer] as $ownership) {
        $this->post("/my-lots/{$this->lot->id}/lot-owners/{$ownership->id}/agent", ['agency' => (string) $agency->id])->assertNotFound();
        $this->post("/my-lots/{$this->lot->id}/lot-owners/{$ownership->id}/agent", [
            'agency' => 'new', 'agency_name' => 'My Realty', 'agency_service_address' => '1 Somewhere St',
        ])->assertNotFound();
        expect($ownership->fresh()->agent_contact_id)->toBeNull();
    }
    expect(Contact::query()->where('organisation_name', 'My Realty')->exists())->toBeFalse()
        ->and(OwnerChange::query()->exists())->toBeFalse();

    // The page offers the dialog on the owner's own card only.
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertDontSee("/my-lots/{$this->lot->id}/lot-owners/{$coOwner->id}/agent", false)
        ->assertSee("/my-lots/{$this->lot->id}/lot-owners/".LotOwner::query()->where('contact_id', $this->owner->id)->value('id').'/agent', false);
});

it('refuses an owner editing a co-owner\'s agent, or an agency that owns a lot (#184)', function () {
    $coAgency = agAgency('Co Realty');
    LotOwner::factory()->create(['lot_id' => $this->lot->id, 'owned_from' => '2021-01-01', 'agent_contact_id' => $coAgency->id]);
    $owning = agLinked('Owning Pty Ltd');
    LotOwner::factory()->create(['contact_id' => $owning->id, 'owned_from' => '2020-01-01']);
    $this->actingAs($this->owner);

    foreach ([$coAgency, $owning] as $agency) {
        $this->post("/my-lots/{$this->lot->id}/agencies/{$agency->id}", [
            'agency_name' => 'Renamed', 'agency_service_address' => '9 New St',
        ])->assertForbidden()->assertSee(AG_REFUSED);
        expect($agency->fresh()->address_for_service)->toBe('2 Hyde St');
    }
});

it('answers 404 for another lot\'s household or ownership', function () {
    $agency = agLinked('Bellingen Realty');
    $lotB = Lot::factory()->create();
    $householdB = Household::factory()->create(['lot_id' => $lotB->id]);
    $ownerB = LotOwner::factory()->create(['lot_id' => $lotB->id]);
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/households/{$householdB->id}/managing-agent", ['agency' => (string) $agency->id, 'applies_from' => '2027-03-01'])
        ->assertNotFound();
    $this->post("/my-lots/{$this->lot->id}/lot-owners/{$ownerB->id}/agent", ['agency' => (string) $agency->id])
        ->assertNotFound();
});

it('blocks removing an agency that is a current agent', function () {
    $agency = agLinked('Bellingen Realty');

    $keys = collect(app(PersonalDataRegistry::class)->blockers($agency))->map(fn (Blocker $b) => $b->key)->all();
    expect($keys)->toContain('current-agent');
});

it('counts every agency email an owner types as a look-up, since a refusal says the person is in BMS (#440)', function () {
    config(['register.owner_lookups_per_day' => 3]);
    Contact::factory()->create(['email' => 'pat@example.test']);
    $ownership = LotOwner::query()->where('contact_id', $this->owner->id)->where('lot_id', $this->lot->id)->firstOrFail();
    $agency = agLinked('Bellingen Realty');
    $agency->email = 'office@example.test';
    $agency->save();
    $this->actingAs($this->owner);
    $new = ['agency' => 'new', 'agency_email' => 'pat@example.test'];

    // One through each of the owner's three forms; the agency's own email asks nothing and is not counted.
    $this->post("/my-lots/{$this->lot->id}/agencies/{$agency->id}", ['agency_name' => 'Bellingen Realty', 'agency_service_address' => '9 New St', 'agency_email' => 'Office@example.test'])->assertSessionHasNoErrors();
    $this->post("/my-lots/{$this->lot->id}/agencies/{$agency->id}", ['agency_email' => 'pat@example.test'])->assertSessionHasErrors(['agency_email' => Agencies::PERSON_EMAIL]);
    $this->post("/my-lots/{$this->lot->id}/households/{$this->household->id}/managing-agent", $new)->assertSessionHasErrors(['agency_email' => Agencies::PERSON_EMAIL]);
    $this->post(route('register.my-lots.lot-owners.agent', [$this->lot->id, $ownership->id], false), $new)->assertSessionHasErrors(['agency_email' => Agencies::PERSON_EMAIL]);

    // Past the limit, a known and an unknown email get the same answer.
    foreach (['pat@example.test', 'nobody@example.test'] as $email) {
        $this->post("/my-lots/{$this->lot->id}/households/{$this->household->id}/managing-agent", ['agency' => 'new', 'agency_email' => $email])
            ->assertSessionHasErrors(['agency_email' => OwnerLookup::TOO_MANY]);
    }
});
