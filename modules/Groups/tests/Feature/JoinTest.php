<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Modules\Groups\Tree\GroupTree;
use Tests\Support\GroupsFixture;

// Joining a group (#460): anyone who takes part joins any focus group or team at once, says since when they have
// been in it, and leaves it. Nobody approves a membership.

beforeEach(function () {
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->focus = GroupsFixture::focusGroup('Built Environment');
    $this->team = GroupsFixture::team('Greywater', $this->focus);
});

function jtMembership(Contact $person, int $groupId): GroupMembership
{
    return GroupMembership::query()->whereNull('withdrawn_at')->where('contact_id', $person->id)->where('group_id', $groupId)->sole();
}

it('makes someone a member at once when they press Join, and mails nobody', function () {
    GroupsFixture::convenor($this->team);
    $sam = GroupsFixture::resident();

    $this->actingAs($sam)->from('/groups')->post(route('groups.join', $this->team->id, false))
        ->assertRedirect('/groups')->assertSessionHas('status', "You're now in {$this->team->label()}, since 20 January 2027. If that should be earlier, change the start day.");

    $membership = jtMembership($sam, $this->team->id);
    expect($membership->state)->toBe(MembershipState::Current)
        ->and($membership->from_date->toDateString())->toBe('2027-01-20')
        ->and($membership->accepted_by)->toBe($sam->id)
        ->and(app(Groups::class)->isMember($sam->id, $this->team))->toBeTrue();
    Mail::assertNothingOutgoing();

    // Pressing it twice changes nothing.
    $this->post(route('groups.join', $this->team->id, false))->assertSessionHasNoErrors();
    expect(GroupMembership::query()->where('contact_id', $sam->id)->count())->toBe(1);
});

it('offers Join on the groups list, a group\'s own page and nowhere for the committee', function () {
    $sam = GroupsFixture::resident();
    $cc = GroupsFixture::committee();
    $join = 'action="'.route('groups.join', $this->team->id, false).'"';

    $this->actingAs($sam)->get('/groups')->assertOk()->assertSee($join, false)->assertDontSee('Ask to join')
        ->assertDontSee('action="'.route('groups.join', $cc->id, false).'"', false);
    $this->get(route('groups.show', $this->team->id, false))->assertOk()->assertSee($join, false);
    $this->get(route('groups.show', $cc->id, false))->assertOk()->assertDontSee('action="'.route('groups.join', $cc->id, false).'"', false);
    $this->post(route('groups.join', $cc->id, false))->assertSessionHasErrors(['group_id' => 'The Coordination Committee is joined by holding a seat on it.']);

    $this->post(route('groups.join', $this->team->id, false));
    $this->get('/groups')->assertSee('Member since 20 Jan 2027')->assertSee('Change start day')->assertSee('action="'.route('groups.leave', $this->team->id, false).'"', false)->assertDontSee($join, false);
});

it('opens a focus group\'s page for someone in two of its teams', function () {
    $sam = GroupsFixture::member($this->team, from: '2020-01-01');
    GroupsFixture::member(GroupsFixture::team('Fire systems', $this->focus), $sam, '2021-01-01');

    $this->actingAs($sam)->get(route('groups.show', $this->focus->id, false))->assertOk()
        ->assertSee('Member since 1 Jan 2020')->assertSee('Member since 1 Jan 2021');
});

it('lets a member say they joined many years ago, keeping the old start on record', function () {
    $sam = GroupsFixture::member($this->team);
    $first = jtMembership($sam, $this->team->id);

    $this->actingAs($sam)->from('/me')->post(route('groups.memberships.start', $first->id, false), ['from' => '2011-03-01'])
        ->assertRedirect('/me')->assertSessionHasNoErrors()->assertSessionHas('status', "You've been in {$this->team->label()} since 1 March 2011.");

    expect(jtMembership($sam, $this->team->id)->from_date->toDateString())->toBe('2011-03-01')
        ->and($first->fresh()->withdrawn_at)->not->toBeNull()
        ->and($first->fresh()->withdrawal_reason)->toBe('The start day was changed to 2011-03-01')
        ->and(app(Groups::class)->isMemberOn($sam->id, $this->team->id, CarbonImmutable::parse('2015-06-01')))->toBeTrue();
    $this->get('/me')->assertOk()->assertSee('Member since 1 Mar 2011');

    // A slip is put right the same way, and the page that still shows the old one says so.
    $this->post(route('groups.memberships.start', jtMembership($sam, $this->team->id)->id, false), ['from' => '2012-03-01'])->assertSessionHasNoErrors();
    expect(jtMembership($sam, $this->team->id)->from_date->toDateString())->toBe('2012-03-01');
    $this->post(route('groups.memberships.start', $first->id, false), ['from' => '2010-01-01'])
        ->assertSessionHasErrors(['from' => 'This membership has changed since you opened the page. Open the page again.']);
});

it('refuses a start in the future, before an earlier membership ended, and after a role began', function () {
    $sam = GroupsFixture::member($this->team, from: '2026-01-01', until: '2026-06-30');
    GroupsFixture::member($this->team, $sam, '2026-09-01');
    $current = GroupMembership::open()->where('contact_id', $sam->id)->sole();
    $start = fn (string $from) => $this->actingAs($sam)->post(route('groups.memberships.start', $current->id, false), ['from' => $from]);

    $start('')->assertSessionHasErrors(['from' => 'Give the day the membership started.']);
    $start('2027-01-21')->assertSessionHasErrors(['from' => 'The start cannot be in the future.']);
    $start('2026-06-30')->assertSessionHasErrors(['from' => 'An earlier membership of this group still ran on that day. Choose a later day.']);

    app(Roles::class)->give($sam, $this->team, Role::Convenor, GroupsFixture::officer(), '2026-10-01');
    $start('2026-10-02')->assertSessionHasErrors(['from' => 'The role as Convenor began on 1 Oct 2026. Choose that day or an earlier one.']);
    expect($current->fresh()->withdrawn_at)->toBeNull();

    // A role holder may still say they joined earlier, and keeps the role.
    $start('2026-07-01')->assertSessionHasNoErrors();
    expect(app(Groups::class)->convenes($sam->id, $this->team))->toBeTrue();
});

it('lets the person, their carer and whoever manages the members change a start day, and nobody else', function () {
    $sam = GroupsFixture::member($this->team);
    $change = fn (Contact $by, string $from) => $this->actingAs($by)->post(route('groups.memberships.start', jtMembership($sam, $this->team->id)->id, false), ['from' => $from]);

    $change(GroupsFixture::resident(), '2020-01-01')->assertForbidden();
    $change(GroupsFixture::member($this->team), '2020-01-01')->assertForbidden();
    $change(Contact::factory()->inGroup('auditors')->create(['details_confirmed_at' => now()]), '2020-01-01')->assertForbidden();
    $change(GroupsFixture::convenor($this->team), '2020-01-01')->assertSessionHasNoErrors()->assertSessionHas('status', "{$sam->name} has been in {$this->team->label()} since 1 January 2020.");
    $change(GroupsFixture::officer(), '2019-01-01')->assertSessionHasNoErrors();

    $carer = GroupsFixture::resident();
    $child = Contact::factory()->child($carer)->create();
    $this->actingAs($carer)->post(route('groups.join', $this->team->id, false), ['person' => $child->id])->assertSessionHasNoErrors();
    $this->post(route('groups.memberships.start', jtMembership($child, $this->team->id)->id, false), ['from' => '2024-01-01'])->assertSessionHasNoErrors();
    expect(jtMembership($child, $this->team->id)->from_date->toDateString())->toBe('2024-01-01');
});

it('carries on the same membership when someone joins again on the day they left, and starts a new one later', function () {
    $sam = GroupsFixture::member($this->team, from: '2015-01-01');
    $this->actingAs($sam)->post(route('groups.leave', $this->team->id, false))->assertSessionHasNoErrors();
    expect(jtMembership($sam, $this->team->id)->until_date->toDateString())->toBe('2027-01-20');

    $this->post(route('groups.join', $this->team->id, false))->assertSessionHasNoErrors();
    expect(jtMembership($sam, $this->team->id)->until_date)->toBeNull()
        ->and(jtMembership($sam, $this->team->id)->from_date->toDateString())->toBe('2015-01-01');

    $this->post(route('groups.leave', $this->team->id, false));
    $this->travelTo(CarbonImmutable::parse('2027-01-22 10:00', 'Australia/Sydney'));
    $this->flushSession();
    $this->actingAs($sam)->post(route('groups.join', $this->team->id, false))->assertSessionHasNoErrors();
    expect(GroupMembership::open()->where('contact_id', $sam->id)->sole()->from_date->toDateString())->toBe('2027-01-22')
        ->and(GroupMembership::query()->where('contact_id', $sam->id)->count())->toBe(2);
});

it('turns a request left from before into the membership when the person joins', function () {
    $sam = GroupsFixture::resident();
    $asked = GroupMembership::factory()->create(['contact_id' => $sam->id, 'group_id' => $this->team->id, 'state' => MembershipState::Requested, 'from_date' => '2026-12-28']);

    $this->actingAs($sam)->get('/groups')->assertSee('action="'.route('groups.join', $this->team->id, false).'"', false)->assertDontSee('Waiting for a convenor');
    $this->post(route('groups.join', $this->team->id, false))->assertSessionHasNoErrors();

    expect(jtMembership($sam, $this->team->id)->id)->toBe($asked->id)
        ->and($asked->fresh()->state)->toBe(MembershipState::Current)
        ->and($asked->fresh()->from_date->toDateString())->toBe('2027-01-20');
});

it('keeps a seat holder on the committee until an officer ends the seat', function () {
    $pat = GroupsFixture::resident();
    $committee = GroupsFixture::committee();
    app(Roles::class)->give($pat, $committee, Role::Secretary, GroupsFixture::officer());

    $this->actingAs($pat)->post(route('groups.leave', $committee->id, false))->assertSessionHasErrors(['group_id' => 'You are on the Coordination Committee through your seat. Ask an officer to end it.']);
    expect(jtMembership($pat, $committee->id)->until_date)->toBeNull();
});

it('refuses a withdrawn group, an organisation, the auditor and a leaving user', function () {
    $sam = GroupsFixture::resident();
    $organisation = Contact::factory()->withoutLogin()->create(['organisation_name' => 'Made-up Housing']);
    expect(fn () => app(Memberships::class)->join($organisation, $this->team, $sam))->toThrow('An organisation joins no group.');

    $auditor = Contact::factory()->inGroup('auditors')->create(['details_confirmed_at' => now()]);
    $this->actingAs($auditor)->post(route('groups.join', $this->team->id, false))->assertForbidden();
    $this->get('/groups')->assertOk()->assertDontSee('/join"', false);
    $this->actingAs(Contact::factory()->leavingUser()->create())->post(route('groups.join', $this->team->id, false))->assertForbidden();

    app(GroupTree::class)->withdraw($this->team, 'Folded', GroupsFixture::officer());
    $this->actingAs($sam)->post(route('groups.join', $this->team->id, false))->assertNotFound();
    expect(GroupMembership::query()->where('contact_id', $sam->id)->exists())->toBeFalse();
});

it('puts each step in the audit trail', function () {
    $sam = GroupsFixture::resident();
    $this->actingAs($sam)->post(route('groups.join', $this->team->id, false));
    $before = AuditEntry::query()->count();
    $this->post(route('groups.memberships.start', jtMembership($sam, $this->team->id)->id, false), ['from' => '2018-07-01']);

    // The old membership withdrawn, and the new one added.
    expect(AuditEntry::query()->count())->toBe($before + 2);
});

it('lets a convenor step down by themselves and stay a member (#460)', function () {
    $sam = GroupsFixture::convenor($this->team);

    $this->actingAs($sam)->get(route('groups.show', $this->team->id, false))->assertOk()
        ->assertSee('Step down as convenor')->assertSee(route('groups.step-down', $this->team->id, false), false);
    $this->post(route('groups.step-down', $this->team->id, false))->assertSessionHasNoErrors()
        ->assertSessionHas('status', "You no longer convene {$this->team->label()}. The membership stays.");

    $role = GroupRole::query()->where('contact_id', $sam->id)->sole();
    expect($role->until_date->toDateString())->toBe('2027-01-20')
        ->and($role->ended_by)->toBe($sam->id)
        ->and(jtMembership($sam, $this->team->id)->until_date)->toBeNull();

    $this->get(route('groups.show', $this->team->id, false))->assertOk()->assertDontSee('Step down as convenor');
    $this->post(route('groups.step-down', $this->team->id, false))->assertSessionHasErrors('role');
    // Nobody steps down for someone else this way.
    $other = GroupsFixture::convenor($this->focus);
    $this->actingAs($sam)->post(route('groups.step-down', $this->focus->id, false), ['person' => $other->id])->assertForbidden();
});

it('lets a convenor leave, which ends the role too (#460)', function () {
    $sam = GroupsFixture::convenor($this->team);

    $this->actingAs($sam)->get(route('groups.index', [], false))->assertOk()->assertSee('You are its convenor. Leaving ends that today too.');
    $this->post(route('groups.leave', $this->team->id, false))->assertSessionHasNoErrors();

    expect(jtMembership($sam, $this->team->id)->until_date->toDateString())->toBe('2027-01-20')
        ->and(GroupRole::query()->where('contact_id', $sam->id)->sole()->until_date->toDateString())->toBe('2027-01-20');
});

it('makes someone a member on the day they worked for a group (#460)', function () {
    $groups = app(Groups::class);
    $officer = GroupsFixture::officer();
    $day = fn (string $d) => CarbonImmutable::parse($d);
    $spans = fn (Contact $c) => GroupMembership::query()->whereNull('withdrawn_at')->where('contact_id', $c->id)->orderBy('from_date')->get()
        ->map(fn ($m) => $m->from_date->toDateString().'/'.($m->until_date?->toDateString() ?? ''))->all();

    $new = GroupsFixture::resident();
    expect($groups->includeDay($new, $this->team->id, $officer, $day('2027-01-10'), true))->toBeTrue()
        ->and($groups->includeDay($new, $this->team->id, $officer, $day('2027-01-12'), true))->toBeFalse()
        ->and($spans($new))->toBe(['2027-01-10/']);
    // An earlier day moves the start, and never makes a second membership.
    $groups->includeDay($new, $this->team->id, $officer, $day('2027-01-05'), true);
    expect($spans($new))->toBe(['2027-01-05/']);

    // Between two memberships the later one starts earlier; after the last one a new one starts.
    $back = GroupsFixture::member($this->team, from: '2020-01-01', until: '2020-12-31');
    GroupsFixture::member($this->team, $back, '2022-01-01', '2022-12-31');
    $groups->includeDay($back, $this->team->id, $officer, $day('2021-06-01'), true);
    expect($spans($back))->toBe(['2020-01-01/2020-12-31', '2021-06-01/2022-12-31']);
    $groups->includeDay($back, $this->team->id, $officer, $day('2026-12-01'), true);
    expect($spans($back))->toBe(['2020-01-01/2020-12-31', '2021-06-01/2022-12-31', '2026-12-01/']);

    // Someone who no longer takes part is a member for that day alone.
    $gone = GroupsFixture::resident();
    $groups->includeDay($gone, $this->team->id, $officer, $day('2027-01-10'), false);
    expect($spans($gone))->toBe(['2027-01-10/2027-01-10']);
});
