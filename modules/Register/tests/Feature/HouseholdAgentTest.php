<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\Moves;
use Tests\Support\PolicyFixture;

const HA_DUPLICATE = 'This household already has a managing agent from that date. Withdraw it first.';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00', 'Australia/Sydney'));
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
    $this->lot = Lot::factory()->create();
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
});

/** The agency of that name, made once with no contact person and linked to an ownership elsewhere, so it is on the list. */
function haAgency(string $name, ?string $address = null): Contact
{
    $found = Contact::query()->where('organisation_name', $name)->first();
    if ($found !== null) {
        return $found;
    }
    $agency = Contact::factory()->organisation($name)->create(['first_name' => '', 'last_name' => '', 'address_for_service' => $address]);
    LotOwner::factory()->create(['agent_contact_id' => $agency->id]);

    return $agency;
}

/** The agency's id as a form posts it. */
function haId(string $name): string
{
    return (string) haAgency($name)->id;
}

/** A record of the named agency from a date; a blank name records "no managing agent". */
function haRecord(string $agent, string $from, ?Household $household = null): HouseholdAgent
{
    return app(Moves::class)->recordHouseholdAgent($household ?? test()->household, $agent === '' ? null : haAgency($agent), $from);
}

it('records a managing agent for a household from a date and shows it on the lot page', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());

    $this->post("/register/households/{$this->household->id}/managing-agent", ['agency' => (string) haAgency('Bellingen Realty', '2 Hyde St')->id, 'applies_from' => '2027-02-01'])
        ->assertRedirect("/register/lots/{$this->lot->id}#household-{$this->household->id}")
        ->assertSessionHas('status', 'The managing agent is saved.');

    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertSeeTextInOrder(['Managing agent', 'Bellingen Realty, 2 Hyde St', 'since 1 Feb 2027']);
    $record = HouseholdAgent::query()->firstOrFail();
    expect(AuditEntry::query()->where('summary', "Managing agent recorded for household #{$this->household->id} from 1 Feb 2027")->exists())->toBeTrue()
        ->and($record->applies_from->toDateString())->toBe('2027-02-01');
});

it('picks the agent in force on a day and falls back when the latest is withdrawn', function () {
    haRecord('A', '2026-01-01');
    $b = haRecord('B', '2027-01-01');
    $household = $this->household->fresh(['agents.agency']);

    expect($household->agentOn('2026-06-01')->agency->organisation_name)->toBe('A')
        ->and($household->agentOn('2027-02-01')->agency->organisation_name)->toBe('B')
        ->and($household->agentOn('2025-12-31'))->toBeNull();

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $b->withdraw('Wrong agency');

    expect($this->household->fresh(['agents.agency'])->agentOn('2027-02-01')->agency->organisation_name)->toBe('A');
});

it('keeps showing today\'s agent as the agent when a later one is recorded for a future date', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    haRecord('Agency B', '2027-01-01');
    haRecord('Agency C', '2027-06-01');

    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertSeeTextInOrder(['Managing agent', 'Agency B', 'since 1 Jan 2027', 'From 1 Jun 2027: Agency C']);
    expect($this->household->fresh(['agents.agency'])->agentOn('2027-03-01')->agency->organisation_name)->toBe('Agency B');
});

it('records no managing agent from a date when the agent is blank', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    haRecord('Agency A', '2026-01-01');

    $this->post("/register/households/{$this->household->id}/managing-agent", ['agency' => '', 'applies_from' => '2027-02-01'])
        ->assertSessionHas('status', 'The managing agent is recorded as none.');

    expect(HouseholdAgent::query()->orderByDesc('id')->first()->agent_contact_id)->toBeNull();
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertSee('No managing agent')->assertDontSeeText('Managing agent: Agency A');
});

it('refuses a second agent for the same household and date', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $this->post("/register/households/{$this->household->id}/managing-agent", ['agency' => haId('One'), 'applies_from' => '2027-02-01'])->assertSessionHasNoErrors();

    $this->post("/register/households/{$this->household->id}/managing-agent", ['agency' => haId('Two'), 'applies_from' => '2027-02-01'])
        ->assertSessionHasErrors(['applies_from' => HA_DUPLICATE]);

    expect(HouseholdAgent::query()->count())->toBe(1);
});

it('allows the same date again once the earlier record is withdrawn', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    haRecord('One', '2027-02-01')->withdraw('Typo');

    $this->post("/register/households/{$this->household->id}/managing-agent", ['agency' => haId('Two'), 'applies_from' => '2027-02-01'])->assertSessionHasNoErrors();

    expect($this->household->fresh()->agentOn('2027-03-01')->agency->organisation_name)->toBe('Two');
});

it('refuses a from-date more than a year ahead, a bad date and an agency not on the list', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $url = "/register/households/{$this->household->id}/managing-agent";

    $this->post($url, ['agency' => haId('X'), 'applies_from' => '2028-03-02'])->assertSessionHasErrors('applies_from');
    $this->post($url, ['agency' => haId('X'), 'applies_from' => 'soon'])->assertSessionHasErrors('applies_from');
    $this->post($url, ['agency' => '999999', 'applies_from' => '2027-03-01'])->assertSessionHasErrors(['agency' => 'Choose an agency from the list.']);
    $this->post($url, ['agency' => haId('X'), 'applies_from' => '2028-03-01'])->assertSessionHasNoErrors();

    expect(HouseholdAgent::query()->count())->toBe(1);
});

it('lets a current owner record the agent and lists it for the Admin Team', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    LotOwner::factory()->create(['lot_id' => $this->lot->id, 'contact_id' => $owner->id, 'owned_from' => '2020-01-01']);
    $this->actingAs($owner);

    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertSee('data-dialog-open="household-agent-'.$this->household->id.'"', false)
        ->assertSee("/my-lots/{$this->lot->id}/households/{$this->household->id}/managing-agent", false);
    $this->post("/my-lots/{$this->lot->id}/households/{$this->household->id}/managing-agent", ['agency' => haId('Owner Realty'), 'applies_from' => '2027-03-01'])
        ->assertRedirect("/register/lots/{$this->lot->id}#household-{$this->household->id}")
        ->assertSessionHas('status', 'The managing agent is saved.');

    expect($this->household->fresh()->agentOn('2027-03-01')->agency->organisation_name)->toBe('Owner Realty');
    $change = OwnerChange::query()->firstOrFail();
    expect($change->kind)->toBe('managing_agent')->and($change->household_id)->toBe($this->household->id)
        ->and($change->contact_id)->toBe($this->household->fresh()->agentOn('2027-03-01')->agent_contact_id);

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $this->get('/owner-changes')->assertOk()->assertSee('Changed a managing agent')->assertSee('Household 7a');
});

it('refuses an owner whose ownership has ended, and a household on another lot', function () {
    $former = Contact::factory()->inGroup('residents')->create();
    LotOwner::factory()->create(['lot_id' => $this->lot->id, 'contact_id' => $former->id, 'owned_from' => '2020-01-01', 'owned_to' => '2027-03-01']);
    $this->actingAs($former);
    $this->post("/my-lots/{$this->lot->id}/households/{$this->household->id}/managing-agent", ['agency' => haId('X'), 'applies_from' => '2027-03-01'])->assertForbidden();

    $owner = Contact::factory()->inGroup('residents')->create();
    LotOwner::factory()->create(['lot_id' => $this->lot->id, 'contact_id' => $owner->id, 'owned_from' => '2020-01-01']);
    $elsewhere = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    $this->actingAs($owner);
    $this->post("/my-lots/{$this->lot->id}/households/{$elsewhere->id}/managing-agent", ['agency' => haId('X'), 'applies_from' => '2027-03-01'])->assertNotFound();

    expect(HouseholdAgent::query()->exists())->toBeFalse()->and(OwnerChange::query()->exists())->toBeFalse();
});

it('refuses a resident and an auditor', function () {
    foreach (['residents', 'auditors'] as $group) {
        $this->actingAs(Contact::factory()->inGroup($group)->create());
        $this->post("/register/households/{$this->household->id}/managing-agent", ['agency' => haId('X'), 'applies_from' => '2027-03-01'])->assertForbidden();
    }

    expect(HouseholdAgent::query()->exists())->toBeFalse();
});

it('hides the agent from people who do not see agents', function () {
    haRecord('Secret Realty', '2027-01-01');
    $this->actingAs(Contact::factory()->inGroup('residents')->create());

    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertDontSee('Secret Realty');
});

it('lets an officer withdraw the record in force, falling back to the earlier agent or to none', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $early = haRecord('Early Realty', '2026-01-01');
    $late = haRecord('Late Realty', '2026-06-01');
    $url = fn ($r) => "/register/household-agents/{$r->id}/withdraw";
    $lotUrl = "/register/lots/{$this->household->lot_id}";

    $this->get($lotUrl)->assertSeeTextInOrder(['Managing agent', 'Late Realty', 'since'])->assertSee($url($late), false);
    $this->post($url($late), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post($url($late), ['reason' => 'Wrong household'])->assertRedirect("{$lotUrl}#household-{$this->household->id}");
    expect($late->fresh()->withdrawal_reason)->toBe('Wrong household');
    $this->get($lotUrl)->assertSeeTextInOrder(['Managing agent', 'Early Realty', 'since']);

    $this->post($url($early), ['reason' => 'Also wrong']);
    $this->get($lotUrl)->assertSee('No managing agent');
});

it('refuses a resident withdrawing a household agent record', function () {
    $record = haRecord('Early Realty', '2026-01-01');
    $this->actingAs(Contact::factory()->inGroup('residents')->create());

    $this->post("/register/household-agents/{$record->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    expect($record->fresh()->withdrawn_at)->toBeNull();
});

it('lists a future record under the agent line and lets an officer withdraw it', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    haRecord('Current Realty', '2027-01-01');
    $future = haRecord('Coming Realty', '2027-09-01');
    $none = haRecord('', '2027-12-01');
    $lotUrl = "/register/lots/{$this->household->lot_id}";

    $this->get($lotUrl)->assertSeeTextInOrder(['Managing agent', 'Current Realty', 'since'])
        ->assertSeeText('From 1 Sep 2027: Coming Realty')->assertSeeText('From 1 Dec 2027: no managing agent')
        ->assertSee("/register/household-agents/{$future->id}/withdraw", false)->assertSee("/register/household-agents/{$none->id}/withdraw", false);

    $this->post("/register/household-agents/{$future->id}/withdraw", ['reason' => 'Lease fell through'])->assertRedirect();
    $this->get($lotUrl)->assertDontSeeText('From 1 Sep 2027');
});

it('refuses an owner whose ownership has ended withdrawing a household agent record', function () {
    $record = haRecord('Early Realty', '2026-01-01');
    $former = Contact::factory()->inGroup('residents')->create();
    LotOwner::factory()->create(['lot_id' => $this->lot->id, 'contact_id' => $former->id, 'owned_from' => '2020-01-01', 'owned_to' => '2027-02-01']);
    $this->actingAs($former);

    $this->post("/my-lots/{$this->lot->id}/household-agents/{$record->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    expect($record->fresh()->withdrawn_at)->toBeNull();
});
