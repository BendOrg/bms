<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Members\GroupMemberships;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Modules\Groups\Tree\GroupTree;
use Tests\Support\GroupsFixture;

// Dated memberships (#367): a membership counts from its "from" day up to and including its "until" day, and
// ending one is a change of state on the record, never an edit away or a withdrawal.

/** The validation message the call stops with, by field. */
function mbdRefusal(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return array_map(fn (array $messages) => $messages[0], $e->errors());
    }

    return [];
}

it('counts a back-dated membership from its start and up to its last day', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::member($team, from: '2026-11-01', until: '2026-12-10');
    $on = fn (string $d) => GroupMembership::currentOn(CarbonImmutable::parse($d))->where('contact_id', $sam->id)->exists();
    expect($on('2026-11-01'))->toBeTrue()->and($on('2026-12-10'))->toBeTrue()->and($on('2026-12-11'))->toBeFalse();
});

it('counts neither a request nor a withdrawn membership, on any day', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $asked = GroupMembership::factory()->create(['group_id' => $team->id, 'state' => MembershipState::Requested]);
    $mistake = GroupMembership::factory()->create(['group_id' => $team->id]);
    $mistake->withdraw('Typed in the wrong group');

    expect(GroupMembership::currentOn(CarbonImmutable::parse('2027-01-20'))->where('group_id', $team->id)->exists())->toBeFalse()
        ->and(app(Groups::class)->isMember($asked->contact_id, $team))->toBeFalse()
        ->and(app(Groups::class)->memberIds($team))->toBe([]);
});

it('adds a current membership from today, accepted by whoever added it, audited', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $officer = GroupsFixture::officer();
    $sam = GroupsFixture::resident();

    $membership = app(Memberships::class)->add($sam, $team, $officer);

    expect($membership->state)->toBe(MembershipState::Current)
        ->and($membership->from_date->toDateString())->toBe('2027-01-20')
        ->and($membership->until_date)->toBeNull()
        ->and($membership->accepted_by)->toBe($officer->id)
        ->and($membership->accepted_at)->not->toBeNull()
        ->and(app(Groups::class)->isMember($sam->id, $team))->toBeTrue()
        ->and(app(Groups::class)->memberIds($team))->toBe([$sam->id])
        ->and(AuditEntry::query()->where('subject_type', GroupMembership::class)->where('action', 'create')->count())->toBe(1);
});

it('back-dates a start, but not into the future and not before the group was added', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00', 'Australia/Sydney'));
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $memberships = app(Memberships::class);
    $officer = GroupsFixture::officer();

    expect(mbdRefusal(fn () => $memberships->add(GroupsFixture::resident(), $team, $officer, '2027-01-21')))->toBe(['from' => 'The start cannot be in the future.'])
        ->and(mbdRefusal(fn () => $memberships->add(GroupsFixture::resident(), $team, $officer, '2027-01-09')))->toBe(['from' => 'The start cannot be before the group was added.'])
        ->and(GroupMembership::count())->toBe(0);

    expect($memberships->add(GroupsFixture::resident(), $team, $officer, '2027-01-10')->from_date->toDateString())->toBe('2027-01-10');
});

it('refuses a second membership while the first has not ended, and an organisation', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $officer = GroupsFixture::officer();
    $sam = GroupsFixture::member($team);

    expect(mbdRefusal(fn () => app(Memberships::class)->add($sam, $team, $officer)))->toBe(['contact_id' => 'They are in this group already.'])
        ->and(mbdRefusal(fn () => app(Memberships::class)->add(Contact::factory()->organisation()->create(), $team, $officer)))->toBe(['contact_id' => 'An organisation joins no group.'])
        ->and(GroupMembership::count())->toBe(1);
});

it('ends a membership on its last day, back-dated or today, and never before its start or in the future', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $officer = GroupsFixture::officer();
    $sam = GroupsFixture::member($team, from: '2027-01-05');
    $membership = GroupMembership::query()->where('contact_id', $sam->id)->sole();
    $memberships = app(Memberships::class);

    expect(mbdRefusal(fn () => $memberships->end($membership, $officer, '2027-01-04')))->toBe(['until' => 'The end cannot be before the start.'])
        ->and(mbdRefusal(fn () => $memberships->end($membership, $officer, '2027-01-21')))->toBe(['until' => 'The end cannot be in the future.']);

    $memberships->end($membership, $officer, '2027-01-12');

    $fresh = $membership->fresh();
    expect($fresh->until_date->toDateString())->toBe('2027-01-12')
        ->and($fresh->withdrawn_at)->toBeNull()
        ->and(GroupMembership::currentOn(CarbonImmutable::parse('2027-01-12'))->whereKey($membership->id)->exists())->toBeTrue()
        ->and(app(Groups::class)->isMember($sam->id, $team))->toBeFalse()
        ->and(AuditEntry::query()->where('subject_type', GroupMembership::class)->where('action', 'update')->count())->toBe(1)
        ->and(mbdRefusal(fn () => $memberships->end($fresh, $officer)))->toBe(['membership' => 'This membership has already ended.']);

    // Ended without a day, it ends today.
    $pat = GroupsFixture::member($team, from: '2027-01-05');
    $memberships->end(GroupMembership::query()->where('contact_id', $pat->id)->sole(), $officer);
    expect(GroupMembership::query()->where('contact_id', $pat->id)->sole()->until_date->toDateString())->toBe('2027-01-20');
});

it('ends the person\'s roles in the group on the day their membership ends', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $officer = GroupsFixture::officer();
    $pat = GroupsFixture::resident();
    $role = app(Roles::class)->give($pat, $team, Role::Convenor, $officer);
    $elsewhere = app(Roles::class)->give($pat, GroupsFixture::team('Fire systems', $team->parent), Role::Convenor, $officer);

    app(Memberships::class)->end(GroupMembership::query()->where('contact_id', $pat->id)->where('group_id', $team->id)->sole(), $officer);

    expect($role->fresh()->until_date->toDateString())->toBe('2027-01-20')
        ->and($role->fresh()->ended_by)->toBe($officer->id)
        ->and($elsewhere->fresh()->until_date)->toBeNull();
});

it('ends memberships and roles on the day a group is withdrawn, and withdraws the requests waiting on it', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $land = GroupsFixture::focusGroup('Land');
    $team = GroupsFixture::team('Orchard', $land);
    $pat = GroupsFixture::convenor($team);
    $sam = GroupsFixture::member($team);
    $asked = GroupMembership::factory()->create(['group_id' => $team->id, 'state' => MembershipState::Requested]);
    $officer = GroupsFixture::officer();
    $speaker = app(Roles::class)->give(GroupsFixture::resident(), GroupsFixture::committee(), Role::Representative, $officer, representsGroup: $team);

    app(GroupTree::class)->withdraw($team, 'Merged into Land', $officer);

    $ended = GroupMembership::query()->where('group_id', $team->id)->whereIn('contact_id', [$pat->id, $sam->id])->get();
    expect($ended)->toHaveCount(2)
        ->and($ended->every(fn (GroupMembership $m) => $m->withdrawn_at === null && $m->until_date->toDateString() === '2027-01-20'))->toBeTrue()
        ->and(GroupRole::query()->where('group_id', $team->id)->sole()->until_date->toDateString())->toBe('2027-01-20')
        ->and(GroupRole::query()->where('group_id', $team->id)->sole()->ended_by)->toBe($officer->id)
        ->and($speaker->fresh()->until_date->toDateString())->toBe('2027-01-20')
        ->and($asked->fresh()->withdrawal_reason)->toBe('The group was withdrawn');
});

it('ticks the groups a person is in and has not left, and syncs ticks into added and ended memberships', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $officer = GroupsFixture::officer();
    $keep = GroupsFixture::focusGroup('Land');
    $leave = GroupsFixture::focusGroup('Social');
    $join = GroupsFixture::focusGroup('Built Environment');
    $sam = GroupsFixture::member($keep);
    GroupsFixture::member($leave, $sam);

    app(GroupMemberships::class)->sync($sam, [$keep->id, $join->id], $officer);

    $left = GroupMembership::query()->where('contact_id', $sam->id)->where('group_id', $leave->id)->sole();
    $joined = GroupMembership::query()->where('contact_id', $sam->id)->where('group_id', $join->id)->sole();
    expect($left->until_date->toDateString())->toBe('2027-01-20')->and($left->withdrawn_at)->toBeNull()
        ->and($joined->accepted_by)->toBe($officer->id)
        ->and(collect(GroupMemberships::groupIds($sam))->sort()->values()->all())->toBe(collect([$keep->id, $join->id])->sort()->values()->all());

    // Saving the same ticks again changes nothing; the group left today is not joined again.
    app(GroupMemberships::class)->sync($sam, GroupMemberships::groupIds($sam), $officer);
    expect(GroupMembership::query()->where('contact_id', $sam->id)->count())->toBe(3);
});

it('cuts a role that ended after a back-dated last day down to that day, so no role outlives its membership', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00', 'Australia/Sydney'));
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $officer = GroupsFixture::officer();
    $pat = GroupsFixture::member($team, from: '2027-01-05');
    $earlier = GroupRole::factory()->create(['contact_id' => $pat->id, 'group_id' => $team->id, 'role' => Role::Convenor, 'from_date' => '2027-01-05', 'until_date' => '2027-01-08']);
    $later = GroupRole::factory()->create(['contact_id' => $pat->id, 'group_id' => $team->id, 'role' => Role::Convenor, 'from_date' => '2027-01-06', 'until_date' => '2027-01-15']);
    $membership = GroupMembership::query()->where('contact_id', $pat->id)->sole();

    app(Memberships::class)->end($membership, $officer, '2027-01-10');

    expect($later->fresh()->until_date->toDateString())->toBe('2027-01-10')
        ->and($earlier->fresh()->until_date->toDateString())->toBe('2027-01-08');

    // One that began after the day refuses the end, as an open one does.
    $sam = GroupsFixture::member($team, from: '2027-01-05');
    GroupRole::factory()->create(['contact_id' => $sam->id, 'group_id' => $team->id, 'role' => Role::Convenor, 'from_date' => '2027-01-12', 'until_date' => '2027-01-15']);
    expect(mbdRefusal(fn () => app(Memberships::class)->end(GroupMembership::query()->where('contact_id', $sam->id)->sole(), $officer, '2027-01-10')))
        ->toBe(['until' => 'Their role as Convenor began after that day. End the role first, or choose a later day.']);
});

it('refuses a back-dated start on or before the last day of the person\'s previous membership', function () {
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00', 'Australia/Sydney'));
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $officer = GroupsFixture::officer();
    $memberships = app(Memberships::class);
    $sam = GroupsFixture::member($team, from: '2027-01-02', until: '2027-01-10');

    expect(mbdRefusal(fn () => $memberships->add($sam, $team, $officer, '2027-01-10')))->toBe(['from' => 'They were still a member then.'])
        ->and(mbdRefusal(fn () => $memberships->add($sam, $team, $officer, '2027-01-01')))->toBe(['from' => 'They were still a member then.']);
    $memberships->add($sam, $team, $officer, '2027-01-11');

    $pat = GroupsFixture::member($team, from: '2027-01-02', until: '2027-01-10');
    $request = $memberships->ask($pat, $team);
    expect(mbdRefusal(fn () => $memberships->accept($request, $officer, '2027-01-09')))->toBe(['from' => 'They were still a member then.'])
        ->and($request->fresh()->state)->toBe(MembershipState::Requested);
    $memberships->accept($request, $officer);
    expect($request->fresh()->state)->toBe(MembershipState::Current);
});
