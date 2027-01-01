<?php

use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Tests\Support\GroupsFixture;

// The groups pages (#368): the tree for everyone who takes part, members only to those who may see them, and
// roles and members changed under their own abilities.

it('shows everyone the tree with convenors and representatives, and members only to those who may see them', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $pat = GroupsFixture::convenor($team);
    $sam = GroupsFixture::member($team);
    $this->actingAs(GroupsFixture::resident())->get(route('groups.show', $team, false))
        ->assertOk()->assertSee($pat->name)->assertDontSee($sam->name);
    $this->actingAs($sam)->get(route('groups.show', $team, false))->assertSee($sam->name);
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get(route('groups.show', $team, false))->assertSee($sam->name)->assertDontSee('End membership');
});

it('shows an empty officer seat on the CC page', function () {
    $cc = GroupsFixture::committee();
    $this->actingAs(GroupsFixture::resident())->get(route('groups.show', $cc, false))->assertSee('Treasurer')->assertSee('Nobody holds this seat');
});

it('leads the CC page with the three seats in order, then the representatives and whom they represent', function () {
    $cc = GroupsFixture::committee();
    $focus = GroupsFixture::focusGroup('Built Environment');
    $treasurer = GroupsFixture::resident();
    $rep = GroupsFixture::resident();
    $by = GroupsFixture::officer();
    app(Roles::class)->give($treasurer, $cc, Role::Treasurer, $by);
    app(Roles::class)->give($rep, $cc, Role::Representative, $by, representsGroup: $focus);

    $html = $this->actingAs(GroupsFixture::resident())->get(route('groups.show', $cc, false))->assertOk()
        ->assertSee($treasurer->name)->assertSee($rep->name)->assertSee('Built Environment')->getContent();
    $at = array_map(fn (string $s) => strpos($html, $s), ['Facilitator', 'Secretary', 'Treasurer', 'Representatives']);
    expect($at)->not->toContain(false)->and($at)->toBe(collect($at)->sort()->values()->all());
});

it('shows the tree to a resident without the add or change controls', function () {
    $focus = GroupsFixture::focusGroup('Built Environment');
    $team = GroupsFixture::team('Greywater', $focus);
    GroupsFixture::convenor($team);

    $this->actingAs(GroupsFixture::resident())->get(route('groups.index', [], false))->assertOk()
        ->assertSee('Greywater')->assertDontSee('Add a focus group');
    $this->actingAs(GroupsFixture::officer())->get(route('groups.index', [], false))->assertSee('Add a focus group');
});

it('lets a team convenor add and end members of their own team, and nobody else\'s', function () {
    $focus = GroupsFixture::focusGroup('Built Environment');
    $team = GroupsFixture::team('Greywater', $focus);
    $other = GroupsFixture::team('Solar', $focus);
    $convenor = GroupsFixture::convenor($team);
    $newcomer = GroupsFixture::resident();

    $this->actingAs($convenor)->post(route('groups.members.store', $other, false), ['contact_id' => $newcomer->id])->assertForbidden();
    $this->post(route('groups.members.store', $team, false), ['contact_id' => $newcomer->id])->assertRedirect(route('groups.show', $team, false));
    expect(app(Groups::class)->isMember($newcomer->id, $team))->toBeTrue();

    $membership = GroupMembership::open()->where('contact_id', $newcomer->id)->where('group_id', $team->id)->sole();
    $stranger = GroupsFixture::member($other);
    $theirs = GroupMembership::open()->where('contact_id', $stranger->id)->sole();
    $this->post(route('groups.members.end', $theirs, false))->assertForbidden();
    $this->post(route('groups.members.end', $membership, false))->assertRedirect(route('groups.show', $team, false));
    // The last day counts: ended today, they are a member until the day is over.
    expect($membership->fresh()->until_date->toDateString())->toBe(now()->toDateString())
        ->and($theirs->fresh()->until_date)->toBeNull();
});

it('lets the convenor of a focus group manage the members of its teams', function () {
    $focus = GroupsFixture::focusGroup('Built Environment');
    $team = GroupsFixture::team('Greywater', $focus);
    $elsewhere = GroupsFixture::team('Finance', GroupsFixture::committee());
    $convenor = GroupsFixture::convenor($focus);
    $newcomer = GroupsFixture::resident();

    $this->actingAs($convenor)->post(route('groups.members.store', $team, false), ['contact_id' => $newcomer->id])->assertRedirect();
    expect(app(Groups::class)->isMember($newcomer->id, $team))->toBeTrue();
    $this->post(route('groups.members.store', $elsewhere, false), ['contact_id' => $newcomer->id])->assertForbidden();
});

it('lets a plain member and a convenor of nothing add no member', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $member = GroupsFixture::member($team);

    $this->actingAs($member)->post(route('groups.members.store', $team, false), ['contact_id' => GroupsFixture::resident()->id])->assertForbidden();
});

it('lets a holder of manage-any-group-members add to any group but the CC, whose members hold its roles', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $cc = GroupsFixture::committee();
    $person = GroupsFixture::resident();
    $this->actingAs(GroupsFixture::officer());

    $this->post(route('groups.members.store', $team, false), ['contact_id' => $person->id])->assertRedirect()->assertSessionHasNoErrors();
    $this->post(route('groups.members.store', $cc, false), ['contact_id' => $person->id])->assertSessionHasErrors('contact_id');
    expect(app(Groups::class)->isMember($person->id, $team))->toBeTrue()
        ->and(app(Groups::class)->isMember($person->id, $cc))->toBeFalse();
});

it('offers names only in the add form, and shows it only to those who may add', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $convenor = GroupsFixture::convenor($team);
    $someone = Contact::factory()->inGroup('residents')->create(['first_name' => 'Nina', 'last_name' => 'Neighbour', 'email' => 'nina.private@example.test', 'details_confirmed_at' => now()]);

    $this->actingAs($convenor)->get(route('groups.show', $team, false))->assertOk()
        ->assertSee('Add a member')->assertSee('Nina Neighbour')->assertDontSee('nina.private@example.test');
    $this->actingAs(GroupsFixture::resident())->get(route('groups.show', $team, false))
        ->assertDontSee('Add a member')->assertDontSee($someone->name);
});

it('lets only holders of manage-group-roles give and end roles', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $convenor = GroupsFixture::convenor($team);
    $person = GroupsFixture::resident();

    $this->actingAs($convenor)->post(route('groups.roles.store', $team, false), ['contact_id' => $person->id, 'role' => 'convenor'])->assertForbidden();

    $this->actingAs(GroupsFixture::officer())->post(route('groups.roles.store', $team, false), ['contact_id' => $person->id, 'role' => 'convenor'])
        ->assertRedirect(route('groups.show', $team, false));
    $role = GroupRole::open()->where('contact_id', $person->id)->sole();
    expect($role->role)->toBe(Role::Convenor);

    $this->actingAs($convenor)->post(route('groups.roles.end', $role, false))->assertForbidden();
    $this->actingAs(GroupsFixture::officer())->post(route('groups.roles.end', $role, false))->assertRedirect(route('groups.show', $team, false));
    expect($role->fresh()->until_date)->not->toBeNull()
        ->and(GroupMembership::open()->where('contact_id', $person->id)->exists())->toBeTrue();
});

it('gives the CC seats and a representative of a group or organisation, and refuses a convenor on the CC', function () {
    $cc = GroupsFixture::committee();
    $focus = GroupsFixture::focusGroup('Built Environment');
    $person = GroupsFixture::resident();
    $this->actingAs(GroupsFixture::officer());

    $this->post(route('groups.roles.store', $cc, false), ['contact_id' => $person->id, 'role' => 'treasurer'])->assertSessionHasNoErrors();
    $this->post(route('groups.roles.store', $cc, false), ['contact_id' => $person->id, 'role' => 'representative', 'represents_group_id' => $focus->id])->assertSessionHasNoErrors();
    $this->post(route('groups.roles.store', $cc, false), ['contact_id' => $person->id, 'role' => 'convenor'])->assertSessionHasErrors('role');
    $this->post(route('groups.roles.store', $cc, false), ['contact_id' => $person->id, 'role' => 'nonsense'])->assertSessionHasErrors('role');
    $this->post(route('groups.roles.store', $cc, false), ['contact_id' => 0, 'role' => 'secretary'])->assertSessionHasErrors('contact_id');
    expect(GroupRole::open()->where('group_id', $cc->id)->count())->toBe(2);
});

it('names the field of a refused date', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $person = GroupsFixture::resident();

    $this->actingAs(GroupsFixture::officer())->post(route('groups.roles.store', $team, false), ['contact_id' => $person->id, 'role' => 'convenor', 'from' => now()->addDay()->toDateString()])
        ->assertSessionHasErrors('from');
});

it('offers no add form on a withdrawn group, which is gone', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $this->actingAs(GroupsFixture::officer())->post(route('groups.withdraw', $team, false), ['reason' => 'Done'])->assertRedirect();

    $this->get(route('groups.show', $team, false))->assertNotFound();
    $this->post(route('groups.members.store', $team, false), ['contact_id' => GroupsFixture::resident()->id])->assertNotFound();
});

it('draws a Groups item in the menu for anyone who takes part', function () {
    $this->actingAs(GroupsFixture::resident())->get('/me')->assertOk()->assertSee('href="/groups"', false);
});

it('keeps showing a role ended with a last day today, and offers no end control for it', function () {
    $cc = GroupsFixture::committee();
    $by = GroupsFixture::officer();
    $holder = GroupsFixture::resident();
    $role = app(Roles::class)->give($holder, $cc, Role::Treasurer, $by);
    app(Roles::class)->end($role, $by);

    $this->actingAs($by)->get(route('groups.show', $cc, false))->assertSee($holder->name)->assertSee('until')
        ->assertDontSee('End role');
});

it('keeps showing a membership ended with a last day today, with that day and no end control', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::member($team, until: BendDate::todayString());

    $this->actingAs(GroupsFixture::officer())->get(route('groups.show', $team, false))
        ->assertSee($sam->name)->assertSee('until '.BendDate::today()->format('j M Y'))->assertDontSee('End membership');
});

it('refuses a convenor ending the membership of a fellow convenor, and lets a holder of manage-group-roles', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $convenor = GroupsFixture::convenor($team);
    $fellow = GroupsFixture::convenor($team);
    $membership = GroupMembership::open()->where('contact_id', $fellow->id)->sole();

    $this->actingAs($convenor)->get(route('groups.show', $team, false))->assertSee('Has a role: an officer ends it first.')
        // Their own row says how to stop by themselves (#462).
        ->assertSee('step down or leave at the top of this page')->assertSee('data-dialog-open="step-down"', false);
    $this->post(route('groups.members.end', $membership, false))
        ->assertSessionHasErrors(['membership' => 'They have a role in this group. An officer has to end that role first.']);
    expect($membership->fresh()->until_date)->toBeNull()->and(GroupRole::open()->where('contact_id', $fellow->id)->exists())->toBeTrue();

    $this->actingAs(GroupsFixture::officer())->post(route('groups.members.end', $membership, false))->assertSessionHasNoErrors();
    expect($membership->fresh()->until_date)->not->toBeNull()->and(GroupRole::open()->where('contact_id', $fellow->id)->exists())->toBeFalse();
});

it('lets a representative speak only for an organisation, not a person', function () {
    $cc = GroupsFixture::committee();
    $person = GroupsFixture::resident();
    $other = GroupsFixture::resident();

    $this->actingAs(GroupsFixture::officer())->post(route('groups.roles.store', $cc, false), ['contact_id' => $person->id, 'role' => 'representative', 'represents_contact_id' => $other->id])
        ->assertSessionHasErrors('represents');
    $organisation = Contact::factory()->organisation()->create();
    $this->post(route('groups.roles.store', $cc, false), ['contact_id' => $person->id, 'role' => 'representative', 'represents_contact_id' => $organisation->id])->assertSessionHasNoErrors();
    expect(GroupRole::open()->where('contact_id', $person->id)->sole()->represents_contact_id)->toBe($organisation->id);
});

it('gives an auditor and a resident a 403 on adding and ending members', function (string $who) {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $member = GroupsFixture::member($team);
    $membership = GroupMembership::open()->where('contact_id', $member->id)->sole();
    $this->actingAs($who === 'auditors' ? Contact::factory()->inGroup('auditors')->create() : GroupsFixture::resident());

    $this->post(route('groups.members.store', $team, false), ['contact_id' => GroupsFixture::resident()->id])->assertForbidden();
    $this->post(route('groups.members.end', $membership, false))->assertForbidden();
    expect($membership->fresh()->until_date)->toBeNull();
})->with(['auditors', 'residents']);

it('asks for a membership\'s start and last day in pop-ups behind buttons, and reopens one that was refused', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $convenor = GroupsFixture::convenor($team);
    $member = GroupsFixture::member($team);
    $membership = GroupMembership::open()->where('contact_id', $member->id)->where('group_id', $team->id)->sole();
    $page = route('groups.show', $team->id, false);

    $html = $this->actingAs($convenor)->get($page)->assertOk()->getContent();
    foreach (["member-start-{$membership->id}" => 'name="from"', "end-membership-{$membership->id}" => 'name="until"'] as $id => $field) {
        expect($html)->toContain("data-dialog-open=\"{$id}\"")
            ->and(Str::between($html, "<dialog id=\"{$id}\"", '</dialog>'))->toContain($field);
    }
    // The convenor's own membership shows twice, at the top and in the list, with a pop-up each.
    preg_match_all('/<dialog id="([^"]+)"/', $html, $ids);
    expect($ids[1])->toBe(array_unique($ids[1]));

    $this->followingRedirects()->from($page)->post(route('groups.memberships.start', $membership->id, false), ['from' => '2099-01-01', 'dialog' => "member-start-{$membership->id}"])
        ->assertOk()->assertSee("<dialog id=\"member-start-{$membership->id}\" data-open-on-load", false);
});

it('keeps the add, rename, move and withdraw forms behind buttons and opens one again when a save is refused', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $page = route('groups.show', $team, false);
    $outside = fn (string $html): string => preg_replace('#<dialog.*?</dialog>#s', '', $html);

    $html = $this->actingAs(GroupsFixture::officer())->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="add-member"')->toContain('data-dialog-open="rename-group"')->toContain('data-dialog-open="move-team"')
        ->and($outside($html))->not->toContain('name="contact_id"')->not->toContain('name="name"')->not->toContain('name="parent_id"')->not->toContain('name="reason"');

    $this->followingRedirects()->from($page)->post("/groups/{$team->id}/members", ['contact_id' => '', 'dialog' => 'add-member'])
        ->assertOk()->assertSee('<dialog id="add-member" data-open-on-load', false);
    $this->followingRedirects()->from($page)->patch("/groups/{$team->id}", ['name' => '', 'dialog' => 'rename-group'])
        ->assertOk()->assertSee('<dialog id="rename-group" data-open-on-load', false);
    $this->followingRedirects()->from($page)->post("/groups/{$team->id}/move", ['dialog' => 'move-team'])
        ->assertOk()->assertSee('<dialog id="move-team" data-open-on-load', false);
});

it('lists the teams on a focus group\'s own page as the overview does (#457)', function () {
    $land = GroupsFixture::focusGroup('Land');
    $orchard = GroupsFixture::team('Orchard', $land);
    $fences = GroupsFixture::team('Fences', $land);
    $elsewhere = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $pat = GroupsFixture::convenor($orchard);
    $page = route('groups.show', $land, false);

    $this->actingAs(GroupsFixture::resident())->get($page)->assertOk()
        ->assertSeeInOrder(['Teams', 'Fences', 'no convenor', 'Orchard', $pat->name])
        ->assertSee('href="'.route('groups.show', $orchard->id, false).'"', false)
        ->assertSee('/join"', false)->assertDontSee('<th scope="col">Members</th>', false)->assertDontSee($elsewhere->name);
    $this->actingAs(GroupsFixture::officer())->get($page)->assertSee('<th scope="col">Members</th>', false)
        ->assertSee('To withdraw this group, move or withdraw its teams first.');

    // A team has none of its own, and the committee lists its own teams.
    $this->get(route('groups.show', $fences, false))->assertDontSee('teams-heading');
    GroupsFixture::team('Budget helpers', GroupsFixture::committee());
    $this->get(route('groups.show', GroupsFixture::committee(), false))->assertSee('teams-heading')->assertSee('Budget helpers');
});
