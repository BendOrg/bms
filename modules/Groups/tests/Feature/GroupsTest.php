<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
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

    $this->get('/groups')->assertOk()->assertSeeInOrder(['Garden', 'Orchard'])->assertSee('no convenor');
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

it('gives a member the convenor role and ends it, and the membership stays', function () {
    $group = Group::factory()->create(['name' => 'Garden']);
    $member = GroupsFixture::member($group, Contact::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']));
    $membership = GroupMembership::query()->where('contact_id', $member->id)->sole();
    $this->actingAs(grOfficer());

    $this->get("/groups/{$group->id}")->assertOk()->assertSee('Mia Member')->assertSee('Nobody convenes this group');
    $this->post("/groups/{$group->id}/roles", ['contact_id' => $member->id, 'role' => 'convenor'])->assertSessionHasNoErrors();

    $role = GroupRole::query()->where('group_id', $group->id)->sole();
    expect($role->contact_id)->toBe($member->id)->and($role->role)->toBe(Role::Convenor)
        ->and(GroupMembership::query()->where('group_id', $group->id)->count())->toBe(1);
    $this->get('/groups')->assertSee('Mia Member');
    $this->get("/groups/{$group->id}")->assertSee('End role')->assertDontSee('Nobody convenes this group');

    $this->post("/groups/roles/{$role->id}/end")->assertSessionHasNoErrors();
    expect($role->fresh()->until_date->toDateString())->toBe('2027-01-20')
        ->and($membership->fresh()->until_date)->toBeNull()
        ->and($membership->fresh()->withdrawn_at)->toBeNull()
        ->and(grAudits(GroupRole::class, 'update'))->toBe(1)
        ->and(grAudits(GroupMembership::class, 'update'))->toBe(0)
        ->and(grAudits(GroupMembership::class, 'withdraw'))->toBe(0);
    $this->post("/groups/roles/{$role->id}/end")->assertSessionHasErrors('role');
    // Ended with last day today, they still hold it today: the page shows the holder and the last day, with no end button.
    $this->get("/groups/{$group->id}")->assertOk()->assertSee('Mia Member')
        ->assertSee('until 20 Jan 2027')->assertDontSee('End role')->assertDontSee('Nobody convenes this group');
    $this->get('/groups')->assertDontSee('no convenor');
});

it('names someone outside the group as convenor, who joins it, and only once', function () {
    $group = Group::factory()->create();
    $person = Contact::factory()->create();

    $this->actingAs(grOfficer())->post("/groups/{$group->id}/roles", ['contact_id' => $person->id, 'role' => 'convenor'])->assertSessionHasNoErrors();
    $this->post("/groups/{$group->id}/roles", ['contact_id' => $person->id, 'role' => 'convenor'])->assertSessionHasErrors(['role' => 'They hold this role already.']);

    expect(GroupMembership::current()->where('group_id', $group->id)->where('contact_id', $person->id)->count())->toBe(1)
        ->and(GroupRole::query()->where('group_id', $group->id)->where('contact_id', $person->id)->sole()->role)->toBe(Role::Convenor);
});

it('refuses a withdrawn person or an organisation as convenor', function () {
    $group = Group::factory()->create();
    $this->actingAs(grOfficer());

    $this->post("/groups/{$group->id}/roles", ['contact_id' => Contact::factory()->create(['withdrawn_at' => now()])->id, 'role' => 'convenor'])->assertSessionHasErrors('contact_id');
    $this->post("/groups/{$group->id}/roles", ['contact_id' => Contact::factory()->organisation()->create()->id, 'role' => 'convenor'])->assertSessionHasErrors('contact_id');
    expect(GroupRole::query()->exists())->toBeFalse();
});

it('offers no convenor on the Coordination Committee, whose roles are its seats and representatives', function () {
    $cc = GroupsFixture::committee();
    GroupsFixture::member($cc, Contact::factory()->create(['first_name' => 'Cam', 'last_name' => 'Member']));
    $this->actingAs(grOfficer());

    $this->get("/groups/{$cc->id}")->assertOk()->assertSee('Cam Member')->assertDontSee('Convenors');
    $this->get('/groups')->assertOk()->assertDontSee('no convenor');
    $this->post("/groups/{$cc->id}/roles", ['contact_id' => Contact::factory()->create()->id, 'role' => 'convenor'])
        ->assertSessionHasErrors(['role' => 'A convenor convenes a focus group or a team.']);
});

it('withdraws a group with a reason, and ends its memberships that day', function () {
    $group = Group::factory()->create(['name' => 'Garden']);
    $memberships = GroupMembership::factory()->count(2)->create(['group_id' => $group->id]);
    $this->actingAs(grOfficer());

    $this->post("/groups/{$group->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/groups/{$group->id}/withdraw", ['reason' => 'Added twice'])->assertRedirect('/groups');

    expect($group->fresh()->withdrawn_at)->not->toBeNull()
        ->and($group->fresh()->withdrawal_reason)->toBe('Added twice')
        ->and(GroupMembership::query()->whereIn('id', $memberships->pluck('id'))->pluck('until_date')->map->toDateString()->all())->toBe(['2027-01-20', '2027-01-20'])
        ->and(grAudits(Group::class, 'withdraw'))->toBe(1);
    $this->get("/groups/{$group->id}")->assertNotFound();
});

it('refuses to withdraw a group while a group within it is current', function () {
    $parent = Group::factory()->create();
    Group::factory()->create(['parent_id' => $parent->id]);

    $this->actingAs(grOfficer())->post("/groups/{$parent->id}/withdraw", ['reason' => 'Done'])->assertSessionHasErrors('reason');
    expect($parent->fresh()->withdrawn_at)->toBeNull();
});

it('keeps changing the tree and its roles to whoever may manage them', function (string $who) {
    $group = Group::factory()->create();
    $member = GroupsFixture::convenor($group, Contact::factory()->create());
    $role = GroupRole::query()->where('contact_id', $member->id)->sole();
    $this->actingAs($who === 'none' ? Contact::factory()->inNoGroup()->create() : grOfficer($who));

    $this->post('/groups', ['name' => 'X', 'kind' => 'team'])->assertForbidden();
    $this->patch("/groups/{$group->id}", ['name' => 'X'])->assertForbidden();
    $this->post("/groups/{$group->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    $this->post("/groups/{$group->id}/roles", ['contact_id' => Contact::factory()->create()->id, 'role' => 'convenor'])->assertForbidden();
    $this->post("/groups/roles/{$role->id}/end")->assertForbidden();

    expect(Group::count())->toBe(1)->and($group->fresh()->withdrawn_at)->toBeNull()
        ->and($role->fresh()->until_date)->toBeNull();
})->with(['residents', 'convenors', 'bookkeepers', 'auditors', 'none']);

it('keeps the groups pages from someone with no log-in group', function () {
    $group = Group::factory()->create();
    $this->actingAs(Contact::factory()->inNoGroup()->create());

    $this->get('/groups')->assertForbidden();
    $this->get("/groups/{$group->id}")->assertForbidden();
});

it('lets the Finance Team and a system admin manage groups', function () {
    $this->actingAs(grOfficer('finance-team'))->get('/groups')->assertOk();
    $this->actingAs(Contact::factory()->systemAdmin()->create(['details_confirmed_at' => now()]))->get('/groups')->assertOk();
});

it('makes a member convenor with a button in the member list, and names the convenors to everyone in one line', function () {
    $group = Group::factory()->create(['name' => 'Garden']);
    $mia = GroupsFixture::member($group, Contact::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']));
    $membership = GroupMembership::query()->where('contact_id', $mia->id)->sole();
    $page = "/groups/{$group->id}";
    $this->actingAs(grOfficer());

    $html = $this->get($page)->assertOk()->assertSee('Nobody convenes this group.')->getContent();
    expect($html)->toContain("data-dialog-open=\"make-convenor-{$membership->id}\"")
        ->and($html)->not->toContain('Give a role to')
        ->and($html)->not->toContain('Give the role');

    $this->followingRedirects()->from($page)
        ->post("/groups/{$group->id}/roles", ['contact_id' => $mia->id, 'role' => 'convenor', 'from' => 'not a day', 'dialog' => "make-convenor-{$membership->id}"])
        ->assertOk()->assertSee("<dialog id=\"make-convenor-{$membership->id}\" data-open-on-load", false);

    $this->post("/groups/{$group->id}/roles", ['contact_id' => $mia->id, 'role' => 'convenor'])->assertSessionHasNoErrors();
    $role = GroupRole::query()->where('group_id', $group->id)->sole();
    $html = $this->get($page)->assertOk()->assertSee('Convened by Mia Member')->getContent();
    expect($html)->toContain("data-dialog-open=\"end-role-{$role->id}\"")
        ->and($html)->not->toContain("data-dialog-open=\"make-convenor-{$membership->id}\"");

    // A resident outside the group sees who convenes it, though not its members.
    $this->actingAs(GroupsFixture::resident())->get($page)->assertOk()->assertSee('Convened by Mia Member')->assertDontSee('make-convenor-', false);
});

it('puts Withdraw last in every member row, after End role and End membership', function () {
    $group = Group::factory()->create(['name' => 'Garden']);
    $mia = GroupsFixture::member($group, Contact::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']));
    $cleo = GroupsFixture::member($group, Contact::factory()->create(['first_name' => 'Cleo', 'last_name' => 'Member']));
    $this->actingAs(grOfficer())->post("/groups/{$group->id}/roles", ['contact_id' => $mia->id, 'role' => 'convenor'])->assertSessionHasNoErrors();

    $html = $this->get("/groups/{$group->id}")->assertOk()->getContent();
    $row = fn (string $name) => Str::before(Str::after($html, "<td>{$name}</td>"), '</tr>');
    $triggers = fn (string $name) => preg_match_all('/data-dialog-open="([a-z]+(?:-[a-z]+)*)-[0-9a-f]+"/', $row($name), $m) ? $m[1] : [];

    expect($triggers('Mia Member'))->toBe(['end-role', 'member-start', 'end-membership', 'withdraw'])
        ->and($triggers('Cleo Member'))->toBe(['make-convenor', 'member-start', 'end-membership', 'withdraw']);
});
