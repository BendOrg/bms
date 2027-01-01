<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Tests\Support\GroupsFixture;

// The Coordination Committee's members are exactly the people who hold a seat or represent a group on it (#387):
// its page lists no members of its own, nobody is added to it directly, and the last seat ending ends the membership.

beforeEach(function () {
    // The groups exist from New Year, so roles can start before today.
    $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00', 'Australia/Sydney'));
    $this->cc = GroupsFixture::committee();
    $this->land = GroupsFixture::focusGroup('Land');
    $this->team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $this->officer = GroupsFixture::officer();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
});

function cmMembership(Contact $person): GroupMembership
{
    return GroupMembership::query()->where('contact_id', $person->id)->where('group_id', test()->cc->id)->sole();
}

it('lists no members on the committee page and offers no way to add one', function () {
    app(Roles::class)->give($pat = GroupsFixture::resident(), $this->cc, Role::Treasurer, $this->officer);

    $this->actingAs($this->officer)->get("/groups/{$this->cc->id}")->assertOk()
        ->assertSee('Officer seats')->assertSee($pat->name)
        ->assertDontSee('id="members-heading"', false)
        ->assertDontSee('Add the member');

    $this->post("/groups/{$this->cc->id}/members", ['contact_id' => GroupsFixture::resident()->id])
        ->assertSessionHasErrors(['contact_id' => 'The Coordination Committee is joined by holding a seat on it.']);
});

it('ends the committee membership with the last seat, on the same day, and keeps it while another role is held', function () {
    $roles = app(Roles::class);
    $pat = GroupsFixture::resident();
    $seat = $roles->give($pat, $this->cc, Role::Secretary, $this->officer, '2027-01-05');
    $rep = $roles->give($pat, $this->cc, Role::Representative, $this->officer, '2027-01-05', representsGroup: $this->land);

    $roles->end($seat, $this->officer, '2027-01-15');
    expect(cmMembership($pat)->until_date)->toBeNull();

    $roles->end($rep, $this->officer, '2027-01-18');
    expect(cmMembership($pat)->until_date->toDateString())->toBe('2027-01-18');
});

it('ends the committee membership today when its only role is withdrawn as a mistake', function () {
    $roles = app(Roles::class);
    $pat = GroupsFixture::resident();
    $role = $roles->give($pat, $this->cc, Role::Treasurer, $this->officer, '2027-01-10');

    $roles->withdraw($role, 'Given to the wrong person');

    expect(cmMembership($pat)->until_date->toDateString())->toBe('2027-01-20');
});

it('leaves a team membership alone when the convenor role ends', function () {
    $team = $this->team;
    $pat = GroupsFixture::resident();
    $role = app(Roles::class)->give($pat, $team, Role::Convenor, $this->officer);

    app(Roles::class)->end($role, $this->officer);

    expect(GroupMembership::query()->where('contact_id', $pat->id)->where('group_id', $team->id)->sole()->until_date)->toBeNull();
});

it('gives a role through a pop-up behind a button, and opens it again with the choices when refused', function () {
    $pat = GroupsFixture::resident();
    $page = "/groups/{$this->cc->id}";

    $html = $this->actingAs($this->officer)->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="give-role"')
        ->and(Str::before($html, '<dialog id="give-role"'))->not->toContain('name="represents_group_id"')
        ->and(Str::after($html, '<dialog id="give-role"'))->toContain('name="represents_group_id"');

    // A representative who speaks for nobody is refused: the pop-up opens again, the person still chosen.
    $this->followingRedirects()->from($page)
        ->post("/groups/{$this->cc->id}/roles", ['contact_id' => $pat->id, 'role' => 'representative', 'dialog' => 'give-role'])
        ->assertOk()
        ->assertSee('<dialog id="give-role" data-open-on-load', false)
        ->assertSee('<option value="'.$pat->id.'" selected', false);
});

it('says inside the pop-up why a role is refused, when no field there shows it (#452)', function () {
    $pat = GroupsFixture::resident();
    $page = "/groups/{$this->cc->id}";

    $html = $this->actingAs($this->officer)->from($page)->followingRedirects()
        ->post("{$page}/roles", ['contact_id' => $pat->id, 'role' => 'treasurer', 'represents_group_id' => $this->land->id, 'dialog' => 'give-role'])
        ->assertOk()->getContent();

    expect(Str::between($html, '<dialog id="give-role"', '</dialog>'))
        ->toContain('role="alert"')->toContain('Only a representative speaks for a group or an organisation.')
        ->toContain('data-shown-when="role" data-shown-value="representative"');
});
