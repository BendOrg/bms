<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;

uses(RefreshDatabase::class);

// Community groups and their convenors, and withdrawing a lot or household added by mistake (#186).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
});

function gwOfficer(string $group = 'admin-team'): Contact
{
    return Contact::factory()->inGroup($group)->create(['details_confirmed_at' => now()]);
}

function gwAudits(string $type, string $action): int
{
    return AuditEntry::query()->where('subject_type', $type)->where('action', $action)->count();
}

it('adds a group, and one within it, audited', function () {
    $this->actingAs(gwOfficer());

    $this->post('/register/groups', ['name' => ' Garden ', 'kind' => 'focus_group'])->assertSessionHasNoErrors();
    $garden = Group::query()->sole();
    expect($garden->name)->toBe('Garden')->and($garden->kind)->toBe('focus_group')->and($garden->parent_id)->toBeNull();

    $this->post('/register/groups', ['name' => 'Orchard', 'kind' => 'team', 'parent_id' => $garden->id])->assertRedirect();
    $orchard = Group::query()->where('name', 'Orchard')->sole();
    expect($orchard->parent_id)->toBe($garden->id)->and(gwAudits(Group::class, 'create'))->toBe(2);

    $this->get('/register/groups')->assertOk()->assertSee('Garden › Orchard')->assertSee('no convenor');
});

it('refuses a group without a name or kind, a name taken beside it, or a withdrawn parent', function () {
    $this->actingAs(gwOfficer());
    $taken = Group::factory()->create(['name' => 'Garden']);
    $gone = Group::factory()->create(['name' => 'Old', 'withdrawn_at' => now()]);

    $this->post('/register/groups', ['name' => '', 'kind' => 'nonsense'])->assertSessionHasErrors(['name', 'kind']);
    $this->post('/register/groups', ['name' => 'Garden', 'kind' => 'team'])->assertSessionHasErrors('name');
    $this->post('/register/groups', ['name' => 'New', 'kind' => 'team', 'parent_id' => $gone->id])->assertSessionHasErrors('parent_id');
    expect(Group::count())->toBe(2);

    // The same name within another group is fine.
    $this->post('/register/groups', ['name' => 'Garden', 'kind' => 'team', 'parent_id' => $taken->id])->assertSessionHasNoErrors();
});

it('renames a group with the old and new name in the audit trail', function () {
    $group = Group::factory()->create(['name' => 'Gardn']);
    $this->actingAs(gwOfficer())->patch("/register/groups/{$group->id}", ['name' => 'Garden'])->assertRedirect("/register/groups/{$group->id}");

    expect($group->fresh()->name)->toBe('Garden');
    $entry = AuditEntry::query()->where('subject_type', Group::class)->where('action', 'update')->sole();
    expect(json_encode([$entry->before_values, $entry->after_values]))->toContain('Gardn')->toContain('Garden');
});

it('names a member as convenor and stands them down, never editing a membership', function () {
    $group = Group::factory()->create(['name' => 'Garden']);
    $member = Contact::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']);
    $first = GroupMembership::factory()->create(['group_id' => $group->id, 'contact_id' => $member->id]);
    $this->actingAs(gwOfficer());

    $this->get("/register/groups/{$group->id}")->assertOk()->assertSee('Mia Member')->assertSee('Make convenor');
    $this->post("/register/groups/{$group->id}/convenors", ['contact_id' => $member->id])->assertSessionHasNoErrors();

    expect($first->fresh()->withdrawn_at)->not->toBeNull()
        ->and(GroupMembership::current()->where('group_id', $group->id)->sole()->group_role)->toBe('convenor');
    $this->get('/register/groups')->assertSee('Mia Member');

    $this->post("/register/groups/{$group->id}/convenors/{$member->id}/stand-down")->assertSessionHasNoErrors();
    expect(GroupMembership::current()->where('group_id', $group->id)->sole()->group_role)->toBe('member')
        ->and(GroupMembership::query()->where('group_id', $group->id)->count())->toBe(3)
        ->and(gwAudits(GroupMembership::class, 'update'))->toBe(0)
        ->and(gwAudits(GroupMembership::class, 'withdraw'))->toBe(2);
});

it('names someone outside the group as convenor, who joins it', function () {
    $group = Group::factory()->create();
    $person = Contact::factory()->create();

    $this->actingAs(gwOfficer())->post("/register/groups/{$group->id}/convenors", ['contact_id' => $person->id])->assertSessionHasNoErrors();
    $this->post("/register/groups/{$group->id}/convenors", ['contact_id' => $person->id])->assertSessionHasNoErrors();

    expect(GroupMembership::current()->where('group_id', $group->id)->where('contact_id', $person->id)->sole()->group_role)->toBe('convenor');
});

it('refuses a withdrawn person or an organisation as convenor, and standing down someone who is not one', function () {
    $group = Group::factory()->create();
    $member = GroupMembership::factory()->create(['group_id' => $group->id]);
    $this->actingAs(gwOfficer());

    $this->post("/register/groups/{$group->id}/convenors", ['contact_id' => Contact::factory()->create(['withdrawn_at' => now()])->id])->assertSessionHasErrors('contact_id');
    $this->post("/register/groups/{$group->id}/convenors", ['contact_id' => Contact::factory()->organisation()->create()->id])->assertSessionHasErrors('contact_id');
    $this->post("/register/groups/{$group->id}/convenors/{$member->contact_id}/stand-down")->assertNotFound();
    expect(GroupMembership::current()->where('group_role', 'convenor')->exists())->toBeFalse();
});

it('withdraws a group with a reason, and its memberships with it', function () {
    $group = Group::factory()->create(['name' => 'Garden']);
    $memberships = GroupMembership::factory()->count(2)->create(['group_id' => $group->id]);
    $this->actingAs(gwOfficer());

    $this->post("/register/groups/{$group->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/register/groups/{$group->id}/withdraw", ['reason' => 'Added twice'])->assertRedirect('/register/groups');

    expect($group->fresh()->withdrawn_at)->not->toBeNull()
        ->and($group->fresh()->withdrawal_reason)->toBe('Added twice')
        ->and(GroupMembership::current()->whereIn('id', $memberships->pluck('id'))->exists())->toBeFalse()
        ->and(gwAudits(Group::class, 'withdraw'))->toBe(1);
    $this->get("/register/groups/{$group->id}")->assertNotFound();
});

it('refuses to withdraw a group while a group within it is current', function () {
    $parent = Group::factory()->create();
    Group::factory()->create(['parent_id' => $parent->id]);

    $this->actingAs(gwOfficer())->post("/register/groups/{$parent->id}/withdraw", ['reason' => 'Done'])->assertSessionHasErrors('reason');
    expect($parent->fresh()->withdrawn_at)->toBeNull();
});

it('keeps the group pages to whoever may manage groups', function (string $who) {
    $group = Group::factory()->create();
    $member = GroupMembership::factory()->create(['group_id' => $group->id, 'group_role' => 'convenor']);
    $this->actingAs($who === 'none' ? Contact::factory()->inNoGroup()->create() : gwOfficer($who));

    $this->get('/register/groups')->assertForbidden();
    $this->get("/register/groups/{$group->id}")->assertForbidden();
    $this->post('/register/groups', ['name' => 'X', 'kind' => 'team'])->assertForbidden();
    $this->patch("/register/groups/{$group->id}", ['name' => 'X'])->assertForbidden();
    $this->post("/register/groups/{$group->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    $this->post("/register/groups/{$group->id}/convenors", ['contact_id' => Contact::factory()->create()->id])->assertForbidden();
    $this->post("/register/groups/{$group->id}/convenors/{$member->contact_id}/stand-down")->assertForbidden();

    expect(Group::count())->toBe(1)->and($group->fresh()->withdrawn_at)->toBeNull()
        ->and($member->fresh()->withdrawn_at)->toBeNull();
})->with(['residents', 'convenors', 'bookkeepers', 'auditors', 'none']);

it('lets the Finance Team and a system admin manage groups, and shows the way in on the register', function () {
    $this->actingAs(gwOfficer('finance-team'))->get('/register/groups')->assertOk();
    $this->get('/register')->assertSee('href="/register/groups"', false);
    $this->actingAs(Contact::factory()->systemAdmin()->create(['details_confirmed_at' => now()]))->get('/register/groups')->assertOk();
    $this->actingAs(gwOfficer('auditors'))->get('/register')->assertDontSee('href="/register/groups"', false);
});

// Households and lots

function gwLot(string $no = 'L5'): array
{
    $lot = Lot::factory()->create(['lot_no' => $no]);
    $first = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5a']);

    return [$lot, $first];
}

it('withdraws a household added by mistake, with a reason, and frees its label', function () {
    [$lot, $first] = gwLot();
    $mistake = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5b']);
    $this->actingAs(gwOfficer());

    $this->get("/register/households/{$mistake->id}/edit")->assertOk()->assertSee('Withdraw this household');
    $this->post("/register/households/{$mistake->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/register/households/{$mistake->id}/withdraw", ['reason' => 'Typed twice'])->assertRedirect("/register/lots/{$lot->id}");

    expect($mistake->fresh()->withdrawn_at)->not->toBeNull()->and($mistake->fresh()->withdrawal_reason)->toBe('Typed twice')
        ->and(gwAudits(Household::class, 'withdraw'))->toBe(1);
    $this->post("/register/lots/{$lot->id}/households", ['label' => '5b'])->assertSessionHasNoErrors();
});

it('refuses to withdraw a household while anything hangs off it, or the lot\'s only one', function (string $what) {
    [$lot, $first] = gwLot();
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5b']);
    match ($what) {
        'a past stay' => Occupancy::factory()->create(['household_id' => $household->id, 'moved_in' => '2020-01-01', 'moved_out' => '2021-01-01']),
        'a current stay' => Occupancy::factory()->create(['household_id' => $household->id]),
        'a managing agent' => tap((new HouseholdAgent)->forceFill(['household_id' => $household->id, 'applies_from' => '2027-01-01']))->save(),
        'an info pack date' => ElectricityAgreement::factory()->create(['household_id' => $household->id]),
        'a signature' => PolicySignature::factory()->create(['household_id' => $household->id]),
        'the only household' => $first->withdraw('Made-up'),
    };

    $this->actingAs(gwOfficer())->get("/register/households/{$household->id}/edit")->assertOk()->assertDontSee('Reason for withdrawing');
    $this->post("/register/households/{$household->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasErrors('reason');
    expect($household->fresh()->withdrawn_at)->toBeNull();
})->with(['a past stay', 'a current stay', 'a managing agent', 'an info pack date', 'a signature', 'the only household']);

it('withdraws a lot added by mistake with its households, and frees its number', function () {
    [$lot, $first] = gwLot('L5');
    $second = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5b']);
    $this->actingAs(gwOfficer());

    $this->get("/register/lots/{$lot->id}/edit")->assertOk()->assertSee('Withdraw this lot');
    $this->post("/register/lots/{$lot->id}/withdraw", ['reason' => 'Wrong number'])->assertRedirect('/register');

    expect($lot->fresh()->withdrawn_at)->not->toBeNull()
        ->and($first->fresh()->withdrawn_at)->not->toBeNull()
        ->and($second->fresh()->withdrawn_at)->not->toBeNull()
        ->and(gwAudits(Lot::class, 'withdraw'))->toBe(1)
        ->and(gwAudits(Household::class, 'withdraw'))->toBe(2);
    $this->get("/register/lots/{$lot->id}")->assertNotFound();

    $this->post('/register/lots/create', ['lot_no' => 'L5', 'unit_entitlement' => '100', 'households_count' => 1, 'household_label' => '5a'])->assertSessionHasNoErrors();
    expect(Lot::current()->where('lot_no', 'L5')->count())->toBe(1);
    $this->post('/register/lots/create', ['lot_no' => 'L5', 'unit_entitlement' => '100', 'households_count' => 1, 'household_label' => '5a'])->assertSessionHasErrors('lot_no');
});

it('refuses to withdraw a lot while it has an owner or anything hangs off a household', function (string $what) {
    [$lot, $first] = gwLot();
    match ($what) {
        'an owner' => LotOwner::factory()->create(['lot_id' => $lot->id]),
        'a stay' => Occupancy::factory()->create(['household_id' => $first->id]),
    };

    $this->actingAs(gwOfficer())->post("/register/lots/{$lot->id}/withdraw", ['reason' => 'Mistake'])->assertSessionHasErrors('reason');
    expect($lot->fresh()->withdrawn_at)->toBeNull()->and($first->fresh()->withdrawn_at)->toBeNull();
})->with(['an owner', 'a stay']);

it('keeps withdrawing lots and households to whoever edits the register', function (string $who) {
    [$lot, $first] = gwLot();
    $second = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5b']);
    $this->actingAs(gwOfficer($who));

    $this->post("/register/households/{$second->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    $this->post("/register/lots/{$lot->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    expect($lot->fresh()->withdrawn_at)->toBeNull()->and($second->fresh()->withdrawn_at)->toBeNull();
})->with(['residents', 'bookkeepers', 'auditors']);
