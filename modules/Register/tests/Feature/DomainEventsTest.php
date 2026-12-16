<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Core\Models\Contact;
use Modules\Register\Api\Events\OwnershipChanged;
use Modules\Register\Api\Events\PersonMovedIn;
use Modules\Register\Api\Events\PersonMovedOut;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\Moves;
use Modules\Register\Register\Ownerships;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
});

it('announces a move-in once, with the stay as other modules read it', function () {
    Event::fake([PersonMovedIn::class, PersonMovedOut::class]);
    $household = Household::factory()->create();

    [$occupancy] = app(Moves::class)->moveIn($household, ['first_name' => 'Sam', 'last_name' => 'Renter', 'role' => 'tenant', 'moved_in' => '2027-01-10'], false);

    Event::assertDispatchedTimes(PersonMovedIn::class, 1);
    Event::assertDispatched(PersonMovedIn::class, fn (PersonMovedIn $e) => $e->stay->id === $occupancy->id
        && $e->stay->contactId === $occupancy->contact_id && $e->stay->householdId === $household->id
        && $e->stay->role === 'tenant' && $e->stay->from->toDateString() === '2027-01-10' && $e->stay->to === null && $e->stay->home);
    Event::assertNotDispatched(PersonMovedOut::class);
});

it('announces the move out of the old home when someone moves within Bend', function () {
    Event::fake([PersonMovedIn::class, PersonMovedOut::class]);
    $person = Contact::factory()->create();
    $old = Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => null]);

    app(Moves::class)->moveIn(Household::factory()->create(), ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2027-01-10'], true);

    Event::assertDispatchedTimes(PersonMovedOut::class, 1);
    Event::assertDispatched(PersonMovedOut::class, fn (PersonMovedOut $e) => $e->stay->id === $old->id && $e->stay->to->toDateString() === '2027-01-09');
    Event::assertDispatchedTimes(PersonMovedIn::class, 1);
});

it('announces a move-out once, giving the last day there', function () {
    Event::fake([PersonMovedOut::class]);
    $stay = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => null]);

    app(Moves::class)->moveOut($stay->id, '2027-01-05', 'Gone');

    Event::assertDispatchedTimes(PersonMovedOut::class, 1);
    Event::assertDispatched(PersonMovedOut::class, fn (PersonMovedOut $e) => $e->stay->id === $stay->id
        && $e->stay->contactId === $stay->contact_id && $e->stay->to->toDateString() === '2027-01-04');
});

it('announces a stay someone records for themselves', function () {
    Event::fake([PersonMovedIn::class]);
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '', 'core.leaving_grace_days' => '7', 'register.stay_max_months' => '6'], '2026-01-01');
    $me = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    $household = Household::factory()->create();

    $this->actingAs($me)->post('/me/stays', ['household_id' => $household->id, 'role' => 'visitor', 'expected_until' => '2027-03-01'])->assertSessionHasNoErrors();

    Event::assertDispatchedTimes(PersonMovedIn::class, 1);
    Event::assertDispatched(PersonMovedIn::class, fn (PersonMovedIn $e) => $e->stay->contactId === $me->id && ! $e->stay->home);
});

it('undoes the move-out when a listener fails', function () {
    $stay = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => null]);
    Event::listen(PersonMovedOut::class, fn () => throw new RuntimeException('Listener failed'));

    expect(fn () => app(Moves::class)->moveOut($stay->id, '2027-01-05', null))->toThrow(RuntimeException::class)
        ->and($stay->fresh()->moved_out)->toBeNull();
});

it('announces each ended ownership and then the new one when an owner replaces the others', function () {
    Event::fake([OwnershipChanged::class]);
    $lot = Lot::factory()->create();
    $seller = LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2020-01-01', 'owned_to' => null]);
    $buyer = Contact::factory()->create();

    $new = app(Ownerships::class)->record($lot, ['mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $buyer->id, 'owned_from' => '2027-01-15']);

    $seen = [];
    Event::assertDispatched(OwnershipChanged::class, function (OwnershipChanged $e) use (&$seen) {
        $seen[] = [$e->ownership->id, $e->ownership->lotId, $e->ownership->to?->toDateString()];

        return true;
    });
    expect($seen)->toBe([[$seller->id, $lot->id, '2027-01-14'], [$new->id, $lot->id, null]]);
});

it('announces an ended ownership', function () {
    Event::fake([OwnershipChanged::class]);
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]));
    $owner = LotOwner::factory()->create(['owned_from' => '2020-01-01', 'owned_to' => null]);

    $this->post("/register/lot-owners/{$owner->id}/end", ['owned_to' => '2027-01-01'])->assertSessionHasNoErrors();

    Event::assertDispatchedTimes(OwnershipChanged::class, 1);
    Event::assertDispatched(OwnershipChanged::class, fn (OwnershipChanged $e) => $e->ownership->id === $owner->id
        && $e->ownership->to->toDateString() === '2026-12-31');
});

it('withdraws the group memberships of a contact withdrawn in Core, through the register\'s listener', function () {
    $person = Contact::factory()->withoutLogin()->create();
    $m = GroupMembership::forceCreate(['contact_id' => $person->id, 'group_id' => Group::factory()->create()->id]);

    $person->withdraw('Typed twice');

    expect($m->fresh()->withdrawn_at)->not->toBeNull()
        ->and($m->fresh()->withdrawal_reason)->toBe('Person withdrawn: Typed twice');
});
