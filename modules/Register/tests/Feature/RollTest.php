<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\Moves;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
});

function rollOwner(Lot $lot, Contact $person, array $over = []): LotOwner
{
    return LotOwner::factory()->create($over + ['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2019-03-01']);
}

/** An agency with no contact person. */
function rollAgency(string $name, ?string $address = null): Contact
{
    return Contact::factory()->organisation($name)->create(['first_name' => '', 'last_name' => '', 'address_for_service' => $address]);
}

function rollStay(Lot $lot, Contact $person, array $over = []): Occupancy
{
    $household = Household::factory()->create(['lot_id' => $lot->id]);

    return Occupancy::factory()->create($over + ['household_id' => $household->id, 'contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2025-07-01']);
}

it('shows each lot with its current owners and tenants', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create(['lot_no' => '7']);
    $jane = Contact::factory()->create(['first_name' => 'Jane', 'last_name' => 'Owner', 'address' => '9 Other St', 'address_for_service' => 'PO Box 12', 'email' => 'jane.owner@example.test']);
    $sam = Contact::factory()->create(['first_name' => 'Sam', 'last_name' => 'Tenant', 'address' => '7 Bend Rd', 'address_for_service' => null]);
    rollOwner($lot, $jane, ['agent_contact_id' => rollAgency('Smith & Co', '4 Main St')->id]);
    $stay = rollStay($lot, $sam);
    app(Moves::class)->recordHouseholdAgent($stay->household, rollAgency('Bellingen Realty', '2 Hyde St'), '2025-01-01');

    $this->get('/register/roll')->assertOk()
        ->assertSee('Bend Management System, printed 20 Jan 2027, 10:00 am')
        ->assertSeeInOrder(['Lot 7', 'Jane', '1 Mar 2019', 'PO Box 12', 'jane.owner@example.test', 'Smith &amp; Co', '4 Main St', 'Sam', '1 Jul 2025', '7 Bend Rd', 'postal address', 'Bellingen Realty'], false);
});

it('puts the lots in lot number order', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    Lot::factory()->create(['lot_no' => '10']);
    Lot::factory()->create(['lot_no' => '9']);

    $this->get('/register/roll')->assertSeeInOrder(['Lot 9', 'Lot 10']);
});

it('leaves out ended and withdrawn ownerships and stays, and family members', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create(['lot_no' => '3']);
    $person = fn (string $name) => Contact::factory()->create(['first_name' => $name, 'last_name' => 'Madeup']);
    rollOwner($lot, $person('Endedowner'), ['owned_to' => '2026-12-31']);
    rollOwner($lot, $person('Withdrawnowner'), ['withdrawn_at' => now(), 'withdrawn_by' => null, 'withdrawal_reason' => 'Mistake']);
    rollOwner($lot, $person('Currentowner'));
    rollStay($lot, $person('Endedtenant'), ['moved_out' => '2026-12-01']);
    rollStay($lot, $person('Withdrawntenant'), ['withdrawn_at' => now(), 'withdrawal_reason' => 'Mistake']);
    rollStay($lot, $person('Familymember'), ['role' => 'family']);
    rollStay($lot, $person('Futuretenant'), ['moved_in' => '2027-03-01']);
    rollStay($lot, $person('Currenttenant'));

    $this->get('/register/roll')->assertOk()
        ->assertSee('Currentowner')->assertSee('Currenttenant')
        ->assertDontSee('Endedowner')->assertDontSee('Withdrawnowner')->assertDontSee('Endedtenant')
        ->assertDontSee('Withdrawntenant')->assertDontSee('Familymember')->assertDontSee('Futuretenant');
});

it('still shows a lot with nobody on it, and leaves out a withdrawn lot', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    Lot::factory()->create(['lot_no' => '4']);
    Lot::factory()->create(['lot_no' => '5', 'withdrawn_at' => now()]);

    $this->get('/register/roll')->assertSee('Lot 4')->assertDontSee('Lot 5')->assertSee('No owner or tenant on record');
});

it('shows No address given when a person has neither address', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    rollOwner(Lot::factory()->create(), Contact::factory()->create(['address' => null, 'address_for_service' => null]));

    $this->get('/register/roll')->assertOk()->assertSee('No address given');
});

it('lists a waiting removal with its roll data and a finished one as Removed person', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create();
    $waiting = Contact::factory()->create(['first_name' => 'Waiting', 'last_name' => 'Person', 'address_for_service' => 'PO Box 77']);
    rollOwner($lot, $waiting);
    (new RemovalRequest)->forceFill(['contact_id' => $waiting->id, 'asked_at' => now(), 'asked_how' => 'on_page', 'asked_by' => $waiting->id, 'status' => 'waiting'])->save();
    $gone = Contact::factory()->create(['first_name' => 'Gone', 'last_name' => 'Person', 'address' => null, 'address_for_service' => null]);
    $gone->forceFill(['removed_at' => now()])->save();
    rollOwner($lot, $gone);

    $this->get('/register/roll')->assertOk()
        ->assertSee('Waiting Person')->assertSee('PO Box 77')
        ->assertSee('Removed person '.$gone->id)->assertDontSee('Gone Person');
});

it('lets Admin Team, Finance Team and Auditors see the roll and refuses residents', function (string $group, int $status) {
    $this->actingAs(Contact::factory()->inGroup($group)->create());

    $this->get('/register/roll')->assertStatus($status);
    if ($status === 200) {
        $this->get('/register')->assertOk()->assertSee('href="/register/roll"', false);
    }
})->with([['admin-team', 200], ['finance-team', 200], ['auditors', 200], ['bookkeepers', 403], ['residents', 403]]);

it('does not offer the roll link to someone who sees the register but not the roll', function () {
    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create());

    $this->get('/register')->assertOk()->assertDontSee('href="/register/roll"', false);
});

it('lists the new owner and not the old one on the day the ownership changes', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create();
    rollOwner($lot, Contact::factory()->create(['first_name' => 'Oldowner', 'last_name' => 'Madeup']), ['owned_to' => '2027-01-20']);
    rollOwner($lot, Contact::factory()->create(['first_name' => 'Newowner', 'last_name' => 'Madeup']), ['owned_from' => '2027-01-20']);

    $this->get('/register/roll')->assertOk()->assertSee('Newowner')->assertDontSee('Oldowner');
});

it('shows the household agent in force today on each tenant row', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create(['lot_no' => '8']);
    $first = rollStay($lot, Contact::factory()->create(['first_name' => 'Firsttenant', 'last_name' => 'Madeup']));
    // A second tenant of the same household, who moved in after the agent was recorded.
    Occupancy::factory()->create(['household_id' => $first->household_id, 'contact_id' => Contact::factory()->create(['first_name' => 'Secondtenant', 'last_name' => 'Madeup'])->id, 'role' => 'tenant', 'moved_in' => '2026-06-01']);
    $other = rollStay($lot, Contact::factory()->create(['first_name' => 'Lonetenant', 'last_name' => 'Madeup']));
    app(Moves::class)->recordHouseholdAgent($first->household, rollAgency('Household Realty', '3 Main St'), '2025-01-01');
    app(Moves::class)->recordHouseholdAgent($first->household, rollAgency('Future Realty'), '2027-06-01');
    $stray = rollStay($lot, Contact::factory()->create(['first_name' => 'Straytenant', 'last_name' => 'Madeup']));

    $html = $this->get('/register/roll')->assertOk()->getContent();

    expect(substr_count($html, 'Household Realty'))->toBe(2)->and(substr_count($html, '3 Main St'))->toBe(2)
        ->and($html)->not->toContain('Future Realty');
    expect($other->household_id)->not->toBe($first->household_id)->and($stray->household_id)->not->toBe($first->household_id);
});

it('shows the agent on a tenant who moved in before the household\'s first agent record', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create(['lot_no' => '9']);
    $tenant = rollStay($lot, Contact::factory()->create(['first_name' => 'Earlytenant', 'last_name' => 'Madeup']), ['moved_in' => '2020-01-01']);
    app(Moves::class)->recordHouseholdAgent($tenant->household, rollAgency('Latecomer Realty'), '2026-01-01');

    $this->get('/register/roll')->assertOk()->assertSee('Latecomer Realty');
});

it('gives the Bend home when a person on the roll has neither address', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $lot = Lot::factory()->create(['lot_no' => '4']);
    $owner = Contact::factory()->create(['first_name' => 'Homey', 'address' => null, 'address_for_service' => null]);
    rollOwner($lot, $owner);
    $home = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 2']);
    Occupancy::factory()->create(['household_id' => $home->id, 'contact_id' => $owner->id, 'role' => 'owner', 'moved_in' => '2019-03-01']);
    $visitor = Contact::factory()->create(['first_name' => 'Visiting', 'address' => null, 'address_for_service' => null]);
    rollOwner(Lot::factory()->create(), $visitor);
    Occupancy::factory()->create(['household_id' => $home->id, 'contact_id' => $visitor->id, 'role' => 'visitor', 'moved_in' => '2027-01-01']);

    $this->get('/register/roll')->assertOk()
        ->assertSeeInOrder(['Homey', 'Lot 4, House 2 at Bend', 'where they live'])
        ->assertSee('No address given');
});
