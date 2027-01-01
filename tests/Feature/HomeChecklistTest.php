<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\WorkHours\Models\CurrencyChoice;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

// The home page's checklist, with every module's items on it (#475): gone once all of them are done.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00', 'Australia/Sydney'));
    WorkHoursRulesFixture::save();
});

function hoclPerson(string $group = 'residents'): Contact
{
    return Contact::factory()->inGroup($group)->create(['details_confirmed_at' => now()]);
}

function hoclOwns(Contact $person, Lot $lot, string $from = '2020-01-01'): LotOwner
{
    return LotOwner::factory()->create(['contact_id' => $person->id, 'lot_id' => $lot->id, 'owned_from' => $from]);
}

it('asks someone who owns nothing only to join a group, until they have', function () {
    $person = hoclPerson();
    $group = GroupsFixture::focusGroup('Land');

    $this->actingAs($person)->get('/')->assertOk()->assertSee('Please set these up')->assertDontSee('Nothing to do right now.')->assertSee('Join a group')->assertSee('href="/groups"', false)
        ->assertDontSee('pays the bills')->assertDontSee('choose dollars');
    $this->post("/groups/{$group->id}/join")->assertSessionHasNoErrors();
    $this->get('/')->assertOk()->assertDontSee('Please set these up')->assertDontSee('Join a group')->assertSee('Nothing to do right now.');
});

it('asks for the payer and the currency of each lot, ticks what is done, and goes once all is done', function () {
    $person = hoclPerson();
    $alone = hoclOwns($person, Lot::factory()->create(['lot_no' => 'L3']));
    $shared = hoclOwns($person, Lot::factory()->create(['lot_no' => 'L12']));
    hoclOwns(hoclPerson(), $shared->lot, '2021-01-01');
    $this->actingAs($person);

    // The only owner of a lot is who pays, so L3 asks for the currency alone.
    $this->get('/')->assertOk()->assertSee('Lot L12: say which owner pays the bills')->assertDontSee('Lot L3: say which')
        ->assertSee('Lot L3: choose dollars or Sapphs for work hours')->assertSee('Lot L12: choose dollars or Sapphs for work hours')
        ->assertSee("/register/lots/{$shared->lot_id}#owner-{$shared->id}", false)->assertDontSee('Done: ');

    $this->post("/my-lots/{$shared->lot_id}/lot-owners/{$shared->id}/receives-invoice")->assertSessionHasNoErrors();
    foreach ([$alone, $shared] as $owner) {
        $this->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'dollars'])->assertSessionHasNoErrors();
    }
    expect(substr_count((string) $this->get('/')->assertSee('Join a group')->getContent(), 'Done: '))->toBe(3);

    $this->post('/groups/'.GroupsFixture::focusGroup('Land')->id.'/join')->assertSessionHasNoErrors();
    $this->get('/')->assertOk()->assertDontSee('Please set these up')->assertDontSee('Done: ');
});

it('asks the currency of the owner who pays, not of the others', function () {
    $lot = Lot::factory()->create(['lot_no' => 'L7']);
    $payer = hoclOwns(hoclPerson(), $lot);
    $other = hoclOwns(hoclPerson(), $lot, '2021-01-01');

    $this->actingAs($other->contact)->get('/')->assertOk()->assertSee('Lot L7: say which owner pays')->assertDontSee('Lot L7: choose dollars');
    $this->actingAs($payer->contact)->get('/')->assertOk()->assertSee('Lot L7: say which owner pays')->assertSee('Lot L7: choose dollars');
});

it('counts a choice an officer recorded', function () {
    $owner = hoclOwns(hoclPerson(), Lot::factory()->create(['lot_no' => 'L7']));
    CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'effective_from' => '2020-01-01']);

    $this->actingAs($owner->contact)->get('/')->assertOk()->assertSeeInOrder(['Done: ', 'Lot L7: choose dollars', 'Join a group']);
});

it('shows nothing to someone who can set none of it: the auditor, and a leaving user', function () {
    $auditor = hoclPerson('auditors');
    hoclOwns($auditor, Lot::factory()->create());
    $this->actingAs($auditor)->get('/')->assertOk()->assertDontSee('Please set these up');

    $leaver = Contact::factory()->leavingUser()->create(['details_confirmed_at' => now()]);
    $this->actingAs($leaver)->get('/')->assertOk()->assertDontSee('Please set these up');
});
