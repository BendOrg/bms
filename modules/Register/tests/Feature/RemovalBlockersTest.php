<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\Blocker;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\Moves;
use Modules\WorkHours\Models\Entry;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00')));

/** @return array<string, string> key => message of every blocker the person has */
function rbBlockersOf(Contact $person): array
{
    return collect(app(PersonalDataRegistry::class)->blockers($person))->mapWithKeys(fn (Blocker $b) => [$b->key => $b->message])->all();
}

function rbWayThroughOf(Contact $person, string $key): ?string
{
    return collect(app(PersonalDataRegistry::class)->blockers($person))->firstWhere('key', $key)?->wayThrough;
}

function rbResident(Household $household, array $over = []): Occupancy
{
    return Occupancy::factory()->create($over + ['household_id' => $household->id, 'contact_id' => Contact::factory()->withoutLogin()->create()->id, 'role' => 'tenant']);
}

it('blocks someone who lives in a household now', function () {
    $household = Household::factory()->create(['label' => 'Upstairs']);
    $stay = rbResident($household);

    expect(rbBlockersOf($stay->contact))->toHaveKey('lives-here')
        ->and(rbBlockersOf($stay->contact)['lives-here'])->toBe('Lives in Upstairs now')
        ->and(rbWayThroughOf($stay->contact, 'lives-here'))->toBe('Move them out first');
});

it('still blocks someone whose move-out date is in the future', function () {
    $stay = rbResident(Household::factory()->create(), ['moved_out' => '2027-02-01']);

    expect(rbBlockersOf($stay->contact))->toHaveKey('lives-here');
});

it('blocks the bill recipient of a household', function () {
    $household = Household::factory()->create(['label' => 'Upstairs']);
    $stay = rbResident($household);

    expect($stay->fresh()->receives_bills)->toBeTrue()
        ->and(rbBlockersOf($stay->contact)['bill-recipient'])->toBe('Receives the bills for Upstairs')
        ->and(rbWayThroughOf($stay->contact, 'bill-recipient'))->toBe('Choose another bill recipient');
});

it('blocks the owner who receives the invoice for a lot', function () {
    $lot = Lot::factory()->create(['lot_no' => '12']);
    $owner = LotOwner::factory()->create(['lot_id' => $lot->id]);

    expect($owner->fresh()->receives_invoice)->toBeTrue()
        ->and(rbBlockersOf($owner->contact)['invoice-recipient'])->toBe('Receives the invoice for Lot 12')
        ->and(rbWayThroughOf($owner->contact, 'invoice-recipient'))->toBe('Choose another owner of that lot to receive it');
});

it('blocks an agency acting for an owner or a household, but not one whose links are past', function () {
    $agency = Contact::factory()->organisation('Made-up Realty')->create();
    LotOwner::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => '12'])->id, 'agent_contact_id' => $agency->id]);
    $messages = collect(app(PersonalDataRegistry::class)->blockers($agency))->where('key', 'current-agent')->pluck('message')->all();
    expect($messages)->toBe(['Agent for Lot 12'])->and(rbWayThroughOf($agency, 'current-agent'))->toBe('Choose another agency there first');

    $household = Household::factory()->create(['label' => 'Upstairs']);
    app(Moves::class)->recordHouseholdAgent($household, $agency, '2027-01-01');
    $messages = collect(app(PersonalDataRegistry::class)->blockers($agency))->where('key', 'current-agent')->pluck('message')->all();
    expect($messages)->toBe(['Agent for Lot 12', 'Agent for Upstairs']);

    $past = Contact::factory()->organisation('Old Realty')->create();
    LotOwner::factory()->create(['agent_contact_id' => $past->id, 'owned_to' => '2027-01-01']);
    app(Moves::class)->recordHouseholdAgent($household, $past, '2020-01-01');
    expect(rbBlockersOf($past))->not->toHaveKey('current-agent');
});

it('blocks a carer, naming the person they care for', function () {
    $link = CarerLink::factory()->create();

    expect(rbBlockersOf($link->carer)['carer'])->toBe('Carer for '.$link->contact->name)
        ->and(rbWayThroughOf($link->carer, 'carer'))->toBe('Hand the care on, or end the link')
        ->and(rbBlockersOf($link->contact))->not->toHaveKey('carer');
});

it('does not block someone whose care has ended', function () {
    $link = CarerLink::factory()->create(['from' => '2020-01-01', 'to' => '2025-01-01']);

    expect(rbBlockersOf($link->carer))->not->toHaveKey('carer');
});

it('blocks the convenor of a group', function () {
    $membership = GroupMembership::factory()->create(['group_role' => 'convenor']);

    expect(rbBlockersOf($membership->contact)['convenor'])->toBe('Convenor of '.$membership->group->label())
        ->and(rbWayThroughOf($membership->contact, 'convenor'))->toBe('Choose another convenor, or stand them down');
    expect(rbBlockersOf(GroupMembership::factory()->create()->contact))->not->toHaveKey('convenor');
});

it('blocks the only system admin, and nobody once there are two', function () {
    $admin = Contact::factory()->systemAdmin()->create();

    expect(rbBlockersOf($admin)['only-system-admin'])->toBe('The only system admin')
        ->and(rbWayThroughOf($admin, 'only-system-admin'))->toBe('Make someone else a system admin');

    Contact::factory()->systemAdmin()->create();

    expect(rbBlockersOf($admin))->not->toHaveKey('only-system-admin');
});

it('lists no blocker for someone who only signed, did hours and left', function () {
    $person = Contact::factory()->withoutLogin()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2026-06-30']);
    Entry::factory()->create(['worker_contact_id' => $person->id]);
    Group::factory()->create();

    expect(rbBlockersOf($person))->toBe([]);
});

it('knows who is on the roll and when they left it', function () {
    $person = Contact::factory()->withoutLogin()->create();
    $roll = app(PersonalDataRegistry::class);

    LotOwner::factory()->create(['contact_id' => $person->id, 'owned_from' => '2015-01-01', 'owned_to' => '2024-03-31']);
    expect($roll->onRoll($person))->toBeFalse()
        ->and($roll->leftRollOn($person)->toDateString())->toBe('2024-03-31');

    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2024-04-01', 'moved_out' => '2025-06-30']);
    expect($roll->onRoll($person))->toBeFalse()
        ->and($roll->leftRollOn($person)->toDateString())->toBe('2025-06-30');

    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2026-01-01']);
    expect($roll->onRoll($person))->toBeTrue();

    $family = Contact::factory()->withoutLogin()->create();
    Occupancy::factory()->create(['contact_id' => $family->id, 'role' => 'family', 'moved_in' => '2020-01-01']);
    expect($roll->onRoll($family))->toBeFalse()->and($roll->leftRollOn($family))->toBeNull();
});

it('knows who ever received bills', function () {
    $roll = app(PersonalDataRegistry::class);
    $stay = rbResident(Household::factory()->create());
    $other = rbResident($stay->household);

    expect($roll->hadBills($stay->contact))->toBeTrue()
        ->and($roll->hadBills($other->contact))->toBeFalse();
});

it('has bills still open while a final account of theirs is not done', function () {
    $roll = app(PersonalDataRegistry::class);
    $stay = rbResident(Household::factory()->create(), ['moved_out' => '2026-12-31']);

    expect($roll->billsStillOpen($stay->contact))->toBeFalse();

    $account = FinalAccount::query()->where('occupancy_id', $stay->id)->first() ?? FinalAccount::forceCreate(['occupancy_id' => $stay->id, 'raised_on' => '2027-01-02']);
    expect($roll->billsStillOpen($stay->contact))->toBeTrue();

    $account->done_on = '2027-01-10';
    $account->save();
    expect($roll->billsStillOpen($stay->contact))->toBeFalse();
});

it('knows a person who only receives the invoice for a lot had bills', function () {
    $owner = LotOwner::factory()->create();

    expect($owner->fresh()->receives_invoice)->toBeTrue()
        ->and(app(PersonalDataRegistry::class)->hadBills($owner->contact))->toBeTrue();
});

it('puts a current owner on the roll', function () {
    $owner = LotOwner::factory()->create(['owned_from' => '2020-01-01']);

    expect(app(PersonalDataRegistry::class)->onRoll($owner->contact))->toBeTrue();
});
