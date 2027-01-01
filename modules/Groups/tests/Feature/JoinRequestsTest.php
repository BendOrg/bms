<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Mail\JoinAnswered;
use Modules\Groups\Mail\JoinRequested;
use Modules\Groups\Members\JoinNotifier;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Modules\Groups\Tree\GroupTree;
use Tests\Support\GroupsFixture;

// Asking to join a group (#369): a request gives no rights until someone who manages the group's members accepts it.

/** The message a call stops with, by field. */
function jrRefusal(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return array_map(fn (array $messages) => $messages[0], $e->errors());
    }

    return [];
}

it('makes a request that gives no rights until a convenor accepts it', function () {
    Mail::fake();
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $pat = GroupsFixture::convenor($team);
    $sam = GroupsFixture::resident();
    $request = app(Memberships::class)->ask($sam, $team);
    expect(app(Groups::class)->isMember($sam->id, $team))->toBeFalse()
        ->and($request->state)->toBe(MembershipState::Requested);
    Mail::assertQueued(JoinRequested::class, fn ($m) => $m->hasTo($pat->email));
    Mail::assertNotQueued(JoinAnswered::class);
    app(Memberships::class)->accept($request, $pat);
    expect(app(Groups::class)->isMember($sam->id, $team))->toBeTrue();
    Mail::assertQueued(JoinAnswered::class, fn ($m) => $m->hasTo($sam->email) && $m->accepted);
});

it('asks the convenors of the team and of its focus group, not the person asking', function () {
    Mail::fake();
    $focus = GroupsFixture::focusGroup('Built Environment');
    $team = GroupsFixture::team('Greywater', $focus);
    $teamConvenor = GroupsFixture::convenor($team);
    $focusConvenor = GroupsFixture::convenor($focus);
    $other = GroupsFixture::convenor(GroupsFixture::focusGroup('Social'));
    app(Memberships::class)->ask(GroupsFixture::resident(), $team);
    Mail::assertQueued(JoinRequested::class, 2);
    Mail::assertQueued(JoinRequested::class, fn ($m) => $m->hasTo($teamConvenor->email));
    Mail::assertQueued(JoinRequested::class, fn ($m) => $m->hasTo($focusConvenor->email));
    Mail::assertNotQueued(JoinRequested::class, fn ($m) => $m->hasTo($other->email));

    // A convenor asking to join the focus group above their own team is not told of their own request.
    expect(app(JoinNotifier::class)->recipients($team, $teamConvenor)->pluck('id')->all())->toBe([$focusConvenor->id]);
});

it('asks the officers who receive join requests when no convenor is left', function () {
    Mail::fake();
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $officer = GroupsFixture::officer();
    $sam = GroupsFixture::resident();
    $request = app(Memberships::class)->ask($sam, $team);
    Mail::assertQueued(JoinRequested::class, 1);
    Mail::assertQueued(JoinRequested::class, fn ($m) => $m->hasTo($officer->email));

    // A holder of manage-any-group-members can accept it.
    $this->actingAs($officer)->post(route('groups.requests.accept', $request->id, false))->assertRedirect();
    expect(app(Groups::class)->isMember($sam->id, $team))->toBeTrue();
});

it('refuses a second request and a request from a member, with one row only', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::resident();
    $memberships = app(Memberships::class);
    $memberships->ask($sam, $team);
    expect(jrRefusal(fn () => $memberships->ask($sam, $team)))->toBe(['group_id' => 'You have already asked to join.']);

    $member = GroupsFixture::member($team);
    expect(jrRefusal(fn () => $memberships->ask($member, $team)))->toBe(['group_id' => 'You are already in this group.'])
        ->and(GroupMembership::where('group_id', $team->id)->count())->toBe(2);
});

it('does not offer the committee, and refuses a request to join it', function () {
    $cc = GroupsFixture::committee();
    $sam = GroupsFixture::resident();
    expect(jrRefusal(fn () => app(Memberships::class)->ask($sam, $cc)))->toBe(['group_id' => 'The Coordination Committee is joined by holding a seat on it.']);
    $this->actingAs($sam)->get('/me')->assertOk()->assertDontSee(route('groups.join', $cc->id, false), false);
});

it('refuses a request to a withdrawn group and withdraws waiting requests with the group', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::resident();
    $request = app(Memberships::class)->ask($sam, $team);

    app(GroupTree::class)->withdraw($team, 'Folded', GroupsFixture::officer());

    expect($request->fresh()->withdrawn_at)->not->toBeNull()
        ->and(jrRefusal(fn () => app(Memberships::class)->ask(GroupsFixture::resident(), $team)))->toBe(['group_id' => 'This group is withdrawn.'])
        ->and(GroupMembership::open()->where('group_id', $team->id)->exists())->toBeFalse();
});

it('lets nobody but a system admin accept their own request', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $admin = GroupsFixture::officer();
    $request = app(Memberships::class)->ask($admin, $team);

    $this->actingAs($admin)->post(route('groups.requests.accept', $request->id, false))->assertSessionHasErrors('membership');
    expect(jrRefusal(fn () => app(Memberships::class)->accept($request, $admin)))->toBe(['membership' => 'You cannot accept your own request. Someone else who manages the group\'s members can, or a system admin.'])
        ->and($request->fresh()->state)->toBe(MembershipState::Requested);
    $this->actingAs($admin)->get(route('groups.show', $team->id, false))->assertOk()
        ->assertSee('Someone else answers your own request')->assertDontSee(route('groups.requests.accept', $request->id, false), false);
});

it('lets a system admin accept their own request, and cancel rather than refuse it (#452)', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $admin = Contact::factory()->systemAdmin()->create();
    $request = app(Memberships::class)->ask($admin, $team);

    $this->actingAs($admin)->get(route('groups.show', $team->id, false))->assertOk()
        ->assertSee(route('groups.requests.accept', $request->id, false), false)->assertDontSee(route('groups.requests.refuse', $request->id, false), false);
    $this->post(route('groups.requests.accept', $request->id, false))->assertSessionHasNoErrors();

    expect($request->fresh()->state)->toBe(MembershipState::Current)
        ->and($request->fresh()->accepted_by)->toBe($admin->id)
        ->and(app(Groups::class)->isMember($admin->id, $team))->toBeTrue();
});

it('keeps a role holder from leaving on My details', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $pat = GroupsFixture::convenor($team);
    $membership = GroupMembership::where('contact_id', $pat->id)->sole();

    $this->actingAs($pat)->get('/me')->assertOk()->assertDontSee(route('groups.leave', $team->id, false), false)->assertSee('You have a role in this group, so you can’t leave it yet.');
    $this->actingAs($pat)->post(route('groups.leave', $team->id, false))
        ->assertSessionHasErrors(['group_id' => 'You have a role in this group, so you can’t leave it yet. Ask an officer to end the role first.']);
    expect($membership->fresh()->until_date)->toBeNull();
});

it('lets a member leave, ending the membership today, and a person who left ask again', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::member($team);
    $this->actingAs($sam)->post(route('groups.leave', $team->id, false))->assertRedirect();
    $membership = GroupMembership::where('contact_id', $sam->id)->sole();
    expect($membership->until_date->toDateString())->toBe(now()->toDateString())
        ->and(jrRefusal(fn () => app(Memberships::class)->leave($sam, $team)))->toBe(['group_id' => 'You are not in this group.'])
        ->and(app(Memberships::class)->ask($sam, $team)->state)->toBe(MembershipState::Requested);
});

it('lets the person cancel a request, which is withdrawn, and nobody else', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::resident();
    $request = app(Memberships::class)->ask($sam, $team);

    $this->actingAs(GroupsFixture::resident())->post(route('groups.requests.cancel', $request->id, false))->assertForbidden();
    $this->actingAs($sam)->get('/me')->assertSee('Waiting for a convenor')->assertSee('Cancel the request');
    $this->actingAs($sam)->post(route('groups.requests.cancel', $request->id, false))->assertRedirect();
    expect($request->fresh()->withdrawn_at)->not->toBeNull()
        ->and(GroupMembership::open()->where('contact_id', $sam->id)->exists())->toBeFalse();
});

it('asks and answers over the web, refusing with a note the person reads in their email', function () {
    Mail::fake();
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $pat = GroupsFixture::convenor($team);
    $sam = GroupsFixture::resident();

    $this->actingAs($sam)->get('/groups')->assertSee('Ask to join');
    $this->actingAs($sam)->post(route('groups.join', $team->id, false))->assertRedirect();
    $request = GroupMembership::where('contact_id', $sam->id)->sole();

    $this->actingAs($sam)->post(route('groups.requests.accept', $request->id, false))->assertForbidden();
    $this->actingAs($sam)->post(route('groups.requests.refuse', $request->id, false), ['note' => 'x'])->assertForbidden();
    $this->actingAs($pat)->get(route('groups.show', $team->id, false))->assertSee('Asking to join')->assertSee($sam->name);
    $this->actingAs($pat)->post(route('groups.requests.refuse', $request->id, false), [])->assertSessionHasErrors('note');

    $this->actingAs($pat)->post(route('groups.requests.refuse', $request->id, false), ['note' => 'The team is full this year.'])->assertRedirect();
    $request->refresh();
    expect($request->withdrawn_at)->not->toBeNull()->and($request->refusal_note)->toBe('The team is full this year.')
        ->and(app(Groups::class)->isMember($sam->id, $team))->toBeFalse();
    Mail::assertQueued(JoinAnswered::class, fn ($m) => $m->hasTo($sam->email) && ! $m->accepted && $m->note === 'The team is full this year.');
    $mail = new JoinAnswered($team, false, 'The team is full this year.');
    $mail->assertSeeInHtml('The team is full this year.');
    $mail->assertSeeInHtml('The request to join '.$team->label().' was not accepted.', false);
    (new JoinAnswered($team, true))->assertSeeInHtml('You are now in '.$team->label().'.', false);
    (new JoinRequested($team, $sam))->assertSeeInHtml($sam->name.' has asked to join '.$team->label().'.', false);

    // The note is personal data: the audit trail keeps it apart from the open values.
    $open = AuditEntry::query()->where('subject_type', 'like', '%GroupMembership')->get()
        ->map(fn ($e) => $e->summary.json_encode($e->before_values).json_encode($e->after_values))->implode(' ');
    expect($open)->not->toContain('The team is full');
});

it('shows a role holder who may not manage members no requests, and the leaving user and the auditor no buttons', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::resident();
    app(Memberships::class)->ask($sam, $team);
    $this->actingAs(GroupsFixture::member($team))->get(route('groups.show', $team->id, false))->assertDontSee('Asking to join');

    $auditor = Contact::factory()->inGroup('auditors')->create(['details_confirmed_at' => now()]);
    $this->actingAs($auditor)->post(route('groups.join', $team->id, false))->assertForbidden();
    $former = Contact::factory()->leavingUser()->create();
    $this->actingAs($former)->post(route('groups.join', $team->id, false))->assertForbidden();
});

it('answers a request when giving the person a role, with the same email', function () {
    Mail::fake();
    $cc = GroupsFixture::committee();
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::resident();
    app(Memberships::class)->ask($sam, $team);
    app(Roles::class)->give($sam, $team, Role::Convenor, GroupsFixture::officer());
    Mail::assertQueued(JoinAnswered::class, fn ($m) => $m->hasTo($sam->email) && $m->accepted);
});

it('asks to join from the groups list, which shows waiting and member, and leaves the committee out (#417)', function () {
    $focus = GroupsFixture::focusGroup('Built Environment');
    $team = GroupsFixture::team('Greywater', $focus);
    $member = GroupsFixture::team('Orchard', $focus);
    $sam = GroupsFixture::resident();
    GroupsFixture::member($member, $sam, '2020-01-01');
    $this->actingAs($sam);

    $html = $this->get('/groups')->assertOk()->getContent();
    expect(substr_count($html, 'action="/groups/'.$team->id.'/join"'))->toBe(1)
        ->and(substr_count($html, 'action="/groups/'.$focus->id.'/join"'))->toBe(1)
        ->and($html)->not->toContain('action="/groups/'.$member->id.'/join"')->toContain("You're a member");
    $committee = Group::query()->where('kind', 'committee')->first();
    if ($committee !== null) {
        expect($html)->not->toContain('action="/groups/'.$committee->id.'/join"');
    }

    $this->post(route('groups.join', $team->id, false))->assertRedirect();
    $this->get('/groups')->assertSee('Waiting for a convenor')->assertSee('Cancel the request');

    // My details keeps only the person's own groups, and sends them to the list for the rest.
    $this->get('/me')->assertOk()->assertSee('Orchard')->assertSee('Find a group to join')->assertDontSee('Ask to join');
});

it('limits the join requests one person may send in an hour, since each one mails the convenors (#440)', function () {
    Mail::fake();
    config(['groups.join_requests_per_hour' => 2]);
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    GroupsFixture::convenor($team);
    $sam = GroupsFixture::resident();
    $ask = fn () => $this->post("/groups/{$team->id}/join");

    $this->actingAs($sam);
    foreach ([1, 2] as $_) {
        $ask()->assertRedirect();
        $this->post('/groups/requests/'.GroupMembership::open()->where('contact_id', $sam->id)->sole()->id.'/cancel')->assertRedirect();
    }
    $ask()->assertStatus(429);
    Mail::assertQueued(JoinRequested::class, 2);

    // Somebody else's requests are counted apart.
    $this->actingAs(GroupsFixture::resident())->post("/groups/{$team->id}/join")->assertRedirect();
});
