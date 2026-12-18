<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Tests\Support\GroupsFixture;

// Community groups and their convenors (#186), at /groups since they moved into the Groups module (#365).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
});

function grOfficer(string $group = 'admin-team'): Contact
{
    return Contact::factory()->inGroup($group)->create(['details_confirmed_at' => now()]);
}

function grAudits(string $type, string $action): int
{
    return AuditEntry::query()->where('subject_type', $type)->where('action', $action)->count();
}

it('adds a group, and one within it, audited', function () {
    $this->actingAs(grOfficer());
    $cc = GroupsFixture::committee();

    $this->post('/groups', ['name' => ' Garden ', 'kind' => 'focus_group', 'parent_id' => $cc->id])->assertSessionHasNoErrors();
    $garden = Group::query()->where('kind', 'focus_group')->sole();
    expect($garden->name)->toBe('Garden')->and($garden->parent_id)->toBe($cc->id);

    $this->post('/groups', ['name' => 'Orchard', 'kind' => 'team', 'parent_id' => $garden->id])->assertRedirect();
    $orchard = Group::query()->where('name', 'Orchard')->sole();
    expect($orchard->parent_id)->toBe($garden->id)->and(grAudits(Group::class, 'create'))->toBe(3);

    $this->get('/groups')->assertOk()->assertSee('Garden › Orchard')->assertSee('no convenor');
});

it('refuses a group without a name or kind, a name taken beside it, or a withdrawn parent', function () {
    $this->actingAs(grOfficer());
    $cc = GroupsFixture::committee();
    $taken = GroupsFixture::focusGroup('Garden');
    $gone = GroupsFixture::focusGroup('Old');
    $gone->withdraw('Stopped');

    $this->post('/groups', ['name' => '', 'kind' => 'nonsense'])->assertSessionHasErrors(['name', 'kind']);
    $this->post('/groups', ['name' => 'Garden', 'kind' => 'focus_group', 'parent_id' => $cc->id])->assertSessionHasErrors('name');
    $this->post('/groups', ['name' => 'New', 'kind' => 'team', 'parent_id' => $gone->id])->assertSessionHasErrors('parent_id');
    expect(Group::count())->toBe(3);

    // The same name within another group is fine.
    $this->post('/groups', ['name' => 'Garden', 'kind' => 'team', 'parent_id' => $taken->id])->assertSessionHasNoErrors();
});

it('renames a group with the old and new name in the audit trail', function () {
    $group = Group::factory()->create(['name' => 'Gardn']);
    $this->actingAs(grOfficer())->patch("/groups/{$group->id}", ['name' => 'Garden'])->assertRedirect("/groups/{$group->id}");

    expect($group->fresh()->name)->toBe('Garden');
    $entry = AuditEntry::query()->where('subject_type', Group::class)->where('action', 'update')->sole();
    expect(json_encode([$entry->before_values, $entry->after_values]))->toContain('Gardn')->toContain('Garden');
});

it('names a member as convenor and stands them down, never editing a membership', function () {
    $group = Group::factory()->create(['name' => 'Garden']);
    $member = Contact::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']);
    $first = GroupMembership::factory()->create(['group_id' => $group->id, 'contact_id' => $member->id]);
    $this->actingAs(grOfficer());

    $this->get("/groups/{$group->id}")->assertOk()->assertSee('Mia Member')->assertSee('Make convenor');
    $this->post("/groups/{$group->id}/convenors", ['contact_id' => $member->id])->assertSessionHasNoErrors();

    expect($first->fresh()->withdrawn_at)->not->toBeNull()
        ->and(GroupMembership::current()->where('group_id', $group->id)->sole()->group_role)->toBe('convenor');
    $this->get('/groups')->assertSee('Mia Member');

    $this->post("/groups/{$group->id}/convenors/{$member->id}/stand-down")->assertSessionHasNoErrors();
    expect(GroupMembership::current()->where('group_id', $group->id)->sole()->group_role)->toBe('member')
        ->and(GroupMembership::query()->where('group_id', $group->id)->count())->toBe(3)
        ->and(grAudits(GroupMembership::class, 'update'))->toBe(0)
        ->and(grAudits(GroupMembership::class, 'withdraw'))->toBe(2);
});

it('names someone outside the group as convenor, who joins it', function () {
    $group = Group::factory()->create();
    $person = Contact::factory()->create();

    $this->actingAs(grOfficer())->post("/groups/{$group->id}/convenors", ['contact_id' => $person->id])->assertSessionHasNoErrors();
    $this->post("/groups/{$group->id}/convenors", ['contact_id' => $person->id])->assertSessionHasNoErrors();

    expect(GroupMembership::current()->where('group_id', $group->id)->where('contact_id', $person->id)->sole()->group_role)->toBe('convenor');
});

it('refuses a withdrawn person or an organisation as convenor, and standing down someone who is not one', function () {
    $group = Group::factory()->create();
    $member = GroupMembership::factory()->create(['group_id' => $group->id]);
    $this->actingAs(grOfficer());

    $this->post("/groups/{$group->id}/convenors", ['contact_id' => Contact::factory()->create(['withdrawn_at' => now()])->id])->assertSessionHasErrors('contact_id');
    $this->post("/groups/{$group->id}/convenors", ['contact_id' => Contact::factory()->organisation()->create()->id])->assertSessionHasErrors('contact_id');
    $this->post("/groups/{$group->id}/convenors/{$member->contact_id}/stand-down")->assertNotFound();
    expect(GroupMembership::current()->where('group_role', 'convenor')->exists())->toBeFalse();
});

it('withdraws a group with a reason, and its memberships with it', function () {
    $group = Group::factory()->create(['name' => 'Garden']);
    $memberships = GroupMembership::factory()->count(2)->create(['group_id' => $group->id]);
    $this->actingAs(grOfficer());

    $this->post("/groups/{$group->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/groups/{$group->id}/withdraw", ['reason' => 'Added twice'])->assertRedirect('/groups');

    expect($group->fresh()->withdrawn_at)->not->toBeNull()
        ->and($group->fresh()->withdrawal_reason)->toBe('Added twice')
        ->and(GroupMembership::current()->whereIn('id', $memberships->pluck('id'))->exists())->toBeFalse()
        ->and(grAudits(Group::class, 'withdraw'))->toBe(1);
    $this->get("/groups/{$group->id}")->assertNotFound();
});

it('refuses to withdraw a group while a group within it is current', function () {
    $parent = Group::factory()->create();
    Group::factory()->create(['parent_id' => $parent->id]);

    $this->actingAs(grOfficer())->post("/groups/{$parent->id}/withdraw", ['reason' => 'Done'])->assertSessionHasErrors('reason');
    expect($parent->fresh()->withdrawn_at)->toBeNull();
});

it('keeps the group pages to whoever may manage groups', function (string $who) {
    $group = Group::factory()->create();
    $member = GroupMembership::factory()->create(['group_id' => $group->id, 'group_role' => 'convenor']);
    $this->actingAs($who === 'none' ? Contact::factory()->inNoGroup()->create() : grOfficer($who));

    $this->get('/groups')->assertForbidden();
    $this->get("/groups/{$group->id}")->assertForbidden();
    $this->post('/groups', ['name' => 'X', 'kind' => 'team'])->assertForbidden();
    $this->patch("/groups/{$group->id}", ['name' => 'X'])->assertForbidden();
    $this->post("/groups/{$group->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    $this->post("/groups/{$group->id}/convenors", ['contact_id' => Contact::factory()->create()->id])->assertForbidden();
    $this->post("/groups/{$group->id}/convenors/{$member->contact_id}/stand-down")->assertForbidden();

    expect(Group::count())->toBe(1)->and($group->fresh()->withdrawn_at)->toBeNull()
        ->and($member->fresh()->withdrawn_at)->toBeNull();
})->with(['residents', 'convenors', 'bookkeepers', 'auditors', 'none']);

it('lets the Finance Team and a system admin manage groups', function () {
    $this->actingAs(grOfficer('finance-team'))->get('/groups')->assertOk();
    $this->actingAs(Contact::factory()->systemAdmin()->create(['details_confirmed_at' => now()]))->get('/groups')->assertOk();
});
