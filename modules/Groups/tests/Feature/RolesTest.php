<?php

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\Blocker;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Groups\Api\Groups;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Tests\Support\GroupsFixture;

// Roles (#367): what a person is called in a group, dated like a membership. Any number of holders, any number
// of roles per person, nothing counted; a role needs a membership of the group, which giving it adds.

/** The validation message the call stops with, by field. */
function rlRefusal(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return array_map(fn (array $messages) => $messages[0], $e->errors());
    }

    return [];
}

it('lets one person convene one team and represent another group', function () {
    $cc = GroupsFixture::committee();
    $sfg = GroupsFixture::focusGroup('Social');
    $nh = GroupsFixture::team('Neighbourhood House', $sfg);
    $roles = app(Roles::class);
    $roles->give($pat = GroupsFixture::resident(), $nh, Role::Convenor, $officer = GroupsFixture::officer());
    $roles->give($pat, $cc, Role::Representative, $officer, representsGroup: $sfg);
    expect(app(Groups::class)->convenes($pat->id, $nh))->toBeTrue()
        ->and(app(Groups::class)->isMember($pat->id, $cc))->toBeTrue();
});

it('names the five roles, the three officer seats from the Act among them, and where each is held', function () {
    $cc = GroupsFixture::committee();
    $land = GroupsFixture::focusGroup('Land');
    $orchard = GroupsFixture::team('Orchard', $land);

    expect(Role::OFFICER_SEATS)->toBe([Role::Facilitator, Role::Secretary, Role::Treasurer])
        ->and(array_map(fn (Role $r) => $r->label(), Role::cases()))->toBe(['Facilitator', 'Secretary', 'Treasurer', 'Convenor', 'Representative'])
        ->and(array_map(fn (Role $r) => $r->isOfficerSeat(), Role::cases()))->toBe([true, true, true, false, false])
        ->and(array_map(fn (Role $r) => [$r->fitsOn($cc), $r->fitsOn($land), $r->fitsOn($orchard)], Role::cases()))->toBe([
            [true, false, false], [true, false, false], [true, false, false], [false, true, true], [true, false, false],
        ]);
});

it('adds the membership with the role, from the same day and accepted by whoever gave it, and both are audited', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00', 'Australia/Sydney'));
    $cc = GroupsFixture::committee();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $officer = GroupsFixture::officer();
    $tess = GroupsFixture::resident();

    $role = app(Roles::class)->give($tess, $cc, Role::Treasurer, $officer, '2027-01-12');

    $membership = GroupMembership::query()->where('contact_id', $tess->id)->sole();
    expect($role->role)->toBe(Role::Treasurer)
        ->and($role->from_date->toDateString())->toBe('2027-01-12')
        ->and($membership->group_id)->toBe($cc->id)
        ->and($membership->from_date->toDateString())->toBe('2027-01-12')
        ->and($membership->accepted_by)->toBe($officer->id)
        ->and(AuditEntry::query()->where('subject_type', GroupRole::class)->where('action', 'create')->sole()->after_values)->toMatchArray(['role' => 'treasurer']);

    // A second role in the same group uses the membership there is.
    app(Roles::class)->give($tess, $cc, Role::Secretary, $officer);
    expect(GroupMembership::query()->where('contact_id', $tess->id)->count())->toBe(1);
});

it('accepts a waiting request to join when the role is given, so the role never counts without a membership', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $orchard = GroupsFixture::team('Orchard', GroupsFixture::focusGroup('Land'));
    $officer = GroupsFixture::officer();
    $sam = GroupsFixture::resident();
    $request = GroupMembership::factory()->create([
        'contact_id' => $sam->id, 'group_id' => $orchard->id, 'state' => 'requested', 'accepted_by' => null, 'accepted_at' => null,
    ]);

    app(Roles::class)->give($sam, $orchard, Role::Convenor, $officer);

    $membership = GroupMembership::query()->where('contact_id', $sam->id)->sole();
    expect($membership->id)->toBe($request->id)
        ->and($membership->state)->toBe(MembershipState::Current)
        ->and($membership->accepted_by)->toBe($officer->id)
        ->and($membership->accepted_at)->not->toBeNull()
        ->and(app(Groups::class)->isMember($sam->id, $orchard))->toBeTrue()
        ->and(app(Groups::class)->convenes($sam->id, $orchard))->toBeTrue();

    // Nobody answers their own request by giving themselves a role.
    $own = GroupMembership::factory()->create(['contact_id' => $officer->id, 'group_id' => GroupsFixture::team('Bees', GroupsFixture::focusGroup('Water'))->id, 'state' => 'requested']);
    expect(rlRefusal(fn () => app(Roles::class)->give($officer, $own->group, Role::Convenor, $officer)))->toBe(['membership' => 'You cannot accept your own request. Someone else who manages the group\'s members can, or a system admin.'])
        ->and($own->fresh()->state)->toBe(MembershipState::Requested);
});

it('makes a representative a member of the group they speak for, from the same day (#456)', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $cc = GroupsFixture::committee();
    $land = GroupsFixture::focusGroup('Land');
    $officer = GroupsFixture::officer();
    $tess = GroupsFixture::resident();

    $role = app(Roles::class)->give($tess, $cc, Role::Representative, $officer, '2027-01-12', representsGroup: $land);

    $membership = GroupMembership::query()->where('contact_id', $tess->id)->where('group_id', $land->id)->sole();
    expect($membership->state)->toBe(MembershipState::Current)
        ->and($membership->from_date->toDateString())->toBe('2027-01-12')
        ->and($membership->accepted_by)->toBe($officer->id);

    // Giving the role up takes them off the committee, not out of their group.
    app(Roles::class)->end($role, $officer);
    expect($membership->fresh()->until_date)->toBeNull();
});

it('leaves the membership of a representative who is in the group already, and accepts a waiting request (#456)', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $cc = GroupsFixture::committee();
    $land = GroupsFixture::focusGroup('Land');
    $officer = GroupsFixture::officer();
    [$in, $asked, $back] = [GroupsFixture::resident(), GroupsFixture::resident(), GroupsFixture::resident()];
    $roles = app(Roles::class);
    $joined = GroupMembership::factory()->create(['contact_id' => $in->id, 'group_id' => $land->id, 'from_date' => '2027-01-15']);
    $request = GroupMembership::factory()->create(['contact_id' => $asked->id, 'group_id' => $land->id, 'state' => 'requested', 'accepted_by' => null, 'accepted_at' => null]);
    GroupMembership::factory()->create(['contact_id' => $back->id, 'group_id' => $land->id, 'from_date' => '2026-01-01', 'until_date' => '2027-01-13']);

    foreach ([$in, $asked, $back] as $person) {
        $roles->give($person, $cc, Role::Representative, $officer, '2027-01-12', representsGroup: $land);
    }

    $of = fn (Contact $c) => GroupMembership::query()->where('contact_id', $c->id)->where('group_id', $land->id)->orderByDesc('id')->get();
    expect($of($in))->toHaveCount(1)
        ->and($joined->fresh()->from_date->toDateString())->toBe('2027-01-15')
        ->and($of($asked))->toHaveCount(1)
        ->and($request->fresh()->state)->toBe(MembershipState::Current)
        // Someone who left the group after the role began is a member again from the day after.
        ->and($of($back)->first()->from_date->toDateString())->toBe('2027-01-14')
        ->and($of($back))->toHaveCount(2);
});

it('says on the page that a representative joins the group too (#456)', function () {
    $cc = GroupsFixture::committee();
    $land = GroupsFixture::focusGroup('Land');
    $tess = GroupsFixture::resident();

    $this->actingAs(GroupsFixture::officer())->get("/groups/{$cc->id}")->assertOk()->assertSee('They join this group too, unless they are in it already');
    $this->post("/groups/{$cc->id}/roles", ['contact_id' => $tess->id, 'role' => 'representative', 'represents_group_id' => $land->id])
        ->assertSessionHas('status', fn (string $s) => str_contains($s, "and a member of {$land->label()}"));
});

it('lets any number hold a role, and refuses only the same role twice to one person', function () {
    $cc = GroupsFixture::committee();
    $social = GroupsFixture::focusGroup('Social');
    $officer = GroupsFixture::officer();
    $roles = app(Roles::class);
    $first = GroupsFixture::resident();

    $roles->give($first, $cc, Role::Treasurer, $officer);
    $roles->give(GroupsFixture::resident(), $cc, Role::Treasurer, $officer);
    $roles->give($first, $cc, Role::Representative, $officer, representsGroup: $social);
    $roles->give($first, $cc, Role::Representative, $officer, representsGroup: GroupsFixture::focusGroup('Land'));

    expect(rlRefusal(fn () => $roles->give($first, $cc, Role::Treasurer, $officer)))->toBe(['role' => 'They hold this role already.'])
        ->and(rlRefusal(fn () => $roles->give($first, $cc, Role::Representative, $officer, representsGroup: $social)))->toBe(['role' => 'They hold this role already.'])
        ->and(GroupRole::count())->toBe(4);
});

it('holds a role only where it belongs, and a representative speaks for one group or one organisation', function () {
    $cc = GroupsFixture::committee();
    $land = GroupsFixture::focusGroup('Land');
    $orchard = GroupsFixture::team('Orchard', $land);
    $bench = Contact::factory()->organisation('Made-up Housing Co-op')->create();
    $officer = GroupsFixture::officer();
    $roles = app(Roles::class);
    $pat = GroupsFixture::resident();

    expect(rlRefusal(fn () => $roles->give($pat, $orchard, Role::Treasurer, $officer)))->toBe(['role' => 'The Treasurer sits on the Coordination Committee.'])
        ->and(rlRefusal(fn () => $roles->give($pat, $land, Role::Representative, $officer, representsGroup: $orchard)))->toBe(['role' => 'A representative sits on the Coordination Committee.'])
        ->and(rlRefusal(fn () => $roles->give($pat, $cc, Role::Convenor, $officer)))->toBe(['role' => 'A convenor convenes a focus group or a team.'])
        ->and(rlRefusal(fn () => $roles->give($pat, $cc, Role::Representative, $officer)))->toBe(['represents' => 'Say whom the representative speaks for: one group or one organisation.'])
        ->and(rlRefusal(fn () => $roles->give($pat, $cc, Role::Representative, $officer, representsGroup: $land, representsOrganisation: $bench)))->toBe(['represents' => 'Say whom the representative speaks for: one group or one organisation.'])
        ->and(rlRefusal(fn () => $roles->give($pat, $cc, Role::Representative, $officer, representsGroup: $cc)))->toBe(['represents' => 'A representative speaks for a focus group or a team.'])
        ->and(rlRefusal(fn () => $roles->give($pat, $cc, Role::Representative, $officer, representsOrganisation: GroupsFixture::resident())))->toBe(['represents' => 'A representative speaks for a group or an organisation, not a person.'])
        ->and(rlRefusal(fn () => $roles->give($pat, $orchard, Role::Convenor, $officer, representsGroup: $land)))->toBe(['represents' => 'Only a representative speaks for a group or an organisation.'])
        ->and(rlRefusal(fn () => $roles->give($bench, $orchard, Role::Convenor, $officer)))->toBe(['contact_id' => 'An organisation joins no group.'])
        ->and(GroupRole::count())->toBe(0)->and(GroupMembership::count())->toBe(0);

    $speaker = $roles->give($pat, $cc, Role::Representative, $officer, representsOrganisation: $bench);
    expect($speaker->represents_contact_id)->toBe($bench->id)->and($speaker->represents_group_id)->toBeNull();
});

it('dates a role like a membership: not in the future, not before they joined, but before BMS knew the group if need be', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00', 'Australia/Sydney'));
    $orchard = GroupsFixture::team('Orchard', GroupsFixture::focusGroup('Land'));
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $officer = GroupsFixture::officer();
    $roles = app(Roles::class);
    $sam = GroupsFixture::member($orchard, from: '2027-01-15');

    expect(rlRefusal(fn () => $roles->give(GroupsFixture::resident(), $orchard, Role::Convenor, $officer, '2027-01-21')))->toBe(['from' => 'The start cannot be in the future.'])
        ->and(rlRefusal(fn () => $roles->give($sam, $orchard, Role::Convenor, $officer, '2027-01-14')))->toBe(['from' => 'The start cannot be before they joined the group.'])
        ->and(GroupRole::count())->toBe(0);

    expect($roles->give(GroupsFixture::resident(), $orchard, Role::Convenor, $officer, '2019-03-01')->from_date->toDateString())->toBe('2019-03-01');
});

it('ends a role on its last day, and keeps the membership', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $orchard = GroupsFixture::team('Orchard', GroupsFixture::focusGroup('Land'));
    $officer = GroupsFixture::officer();
    $pat = GroupsFixture::convenor($orchard, from: '2027-01-05');
    $role = GroupRole::query()->where('contact_id', $pat->id)->sole();
    $roles = app(Roles::class);

    expect(rlRefusal(fn () => $roles->end($role, $officer, '2027-01-04')))->toBe(['until' => 'The end cannot be before the start.'])
        ->and(rlRefusal(fn () => $roles->end($role, $officer, '2027-01-21')))->toBe(['until' => 'The end cannot be in the future.']);

    $roles->end($role, $officer, '2027-01-19');

    expect($role->fresh()->until_date->toDateString())->toBe('2027-01-19')
        ->and($role->fresh()->ended_by)->toBe($officer->id)
        ->and(GroupRole::currentOn(CarbonImmutable::parse('2027-01-19'))->whereKey($role->id)->exists())->toBeTrue()
        ->and(app(Groups::class)->convenes($pat->id, $orchard))->toBeFalse()
        ->and(app(Groups::class)->convenorIds($orchard))->toBe([])
        ->and(app(Groups::class)->isMember($pat->id, $orchard))->toBeTrue()
        ->and(rlRefusal(fn () => $roles->end($role->fresh(), $officer)))->toBe(['role' => 'This role has already ended.']);
});

it('reads the convenors from the convenor roles current today', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $land = GroupsFixture::focusGroup('Land');
    $orchard = GroupsFixture::team('Orchard', $land);
    $pat = GroupsFixture::convenor($orchard);
    $kim = GroupsFixture::convenor($orchard);
    $sam = GroupsFixture::member($orchard);
    GroupRole::factory()->create(['group_id' => $orchard->id, 'role' => Role::Convenor, 'from_date' => '2026-01-01', 'until_date' => '2027-01-19']);

    expect(app(Groups::class)->convenorIds($orchard))->toBe([$pat->id, $kim->id])
        ->and(app(Groups::class)->convenes($sam->id, $orchard))->toBeFalse()
        ->and(app(Groups::class)->convenes($pat->id, $land))->toBeFalse()
        ->and(app(Groups::class)->memberIds($orchard))->toBe([$pat->id, $kim->id, $sam->id]);
});

it('withdraws the roles of a contact withdrawn in Core, with its memberships', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $orchard = GroupsFixture::team('Orchard', GroupsFixture::focusGroup('Land'));
    $pat = GroupsFixture::convenor($orchard, Contact::factory()->withoutLogin()->create());

    $pat->withdraw('Typed twice');

    expect(GroupRole::query()->where('contact_id', $pat->id)->sole()->withdrawal_reason)->toBe('Person withdrawn: Typed twice')
        ->and(GroupMembership::query()->where('contact_id', $pat->id)->sole()->withdrawal_reason)->toBe('Person withdrawn: Typed twice');
});

it('blocks removing the data of someone who holds a role, until another holds it or it ends', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $blockers = fn (Contact $person) => collect(app(PersonalDataRegistry::class)->blockers($person))->keyBy(fn (Blocker $b) => $b->key);
    $cc = GroupsFixture::committee();
    $orchard = GroupsFixture::team('Orchard', GroupsFixture::focusGroup('Land'));
    $pat = GroupsFixture::convenor($orchard);
    $tess = GroupsFixture::resident();
    app(Roles::class)->give($tess, $cc, Role::Treasurer, GroupsFixture::officer());

    $convenor = $blockers($pat)->get('convenor');
    expect($convenor?->message)->toBe('Convenor of Land › Orchard')
        ->and($convenor?->wayThrough)->toBe('Give the role to someone else, or end it')
        ->and($convenor?->link)->toBe('/groups/'.$orchard->id)
        ->and($blockers($tess)->get('treasurer')?->message)->toBe('Treasurer of Coordination Committee')
        ->and($blockers(GroupsFixture::member($orchard)))->toBeEmpty();
});

it('keeps one convenor: giving the role ends the old convenor\'s the day before the new one starts (#389)', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00', 'Australia/Sydney'));
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $officer = GroupsFixture::officer();
    $roles = app(Roles::class);
    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Australia/Sydney'));
    $old = $roles->give($ann = GroupsFixture::resident(), $team, Role::Convenor, $officer);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));

    $new = $roles->give($ben = GroupsFixture::resident(), $team, Role::Convenor, $officer);

    expect($old->fresh()->until_date->toDateString())->toBe('2027-01-19')
        ->and($old->fresh()->ended_by)->toBe($officer->id)
        ->and($new->from_date->toDateString())->toBe('2027-01-20')
        ->and(app(Groups::class)->convenes($ann->id, $team))->toBeFalse()
        ->and(app(Groups::class)->convenes($ben->id, $team))->toBeTrue()
        // Ann stays a member of the team.
        ->and(app(Groups::class)->isMember($ann->id, $team))->toBeTrue();
});

it('withdraws a convenor replaced on the day they began, and refuses a new one who would start earlier', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00', 'Australia/Sydney'));
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $officer = GroupsFixture::officer();
    $roles = app(Roles::class);
    $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00', 'Australia/Sydney'));
    $old = $roles->give(GroupsFixture::resident(), $team, Role::Convenor, $officer);

    // Back-dated to before the current convenor began: refused, nothing changes.
    expect(rlRefusal(fn () => $roles->give(GroupsFixture::resident(), $team, Role::Convenor, $officer, '2027-01-08')))
        ->toHaveKey('from')
        ->and($old->fresh()->until_date)->toBeNull()
        ->and($old->fresh()->withdrawn_at)->toBeNull();

    // The same day, to correct the pick: the first is withdrawn, so it never counted.
    $new = $roles->give($ben = GroupsFixture::resident(), $team, Role::Convenor, $officer);
    expect($old->fresh()->withdrawn_at)->not->toBeNull()
        ->and($new->fresh()->withdrawn_at)->toBeNull()
        ->and(GroupRole::current()->where('group_id', $team->id)->where('role', Role::Convenor->value)->pluck('contact_id')->all())->toBe([$ben->id]);
});

it('says in the Make convenor pop-up whose role it ends', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    GroupsFixture::convenor($team, Contact::factory()->create(['first_name' => 'Ann', 'last_name' => 'Old']));
    GroupsFixture::member($team, Contact::factory()->create(['first_name' => 'Ben', 'last_name' => 'New']));

    $this->actingAs(GroupsFixture::officer())->get("/groups/{$team->id}")->assertOk()
        ->assertSee('This ends Ann Old’s role as convenor', false);
});
