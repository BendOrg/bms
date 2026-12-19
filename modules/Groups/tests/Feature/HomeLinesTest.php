<?php

use Illuminate\Support\Facades\Mail;
use Modules\Groups\Members\Memberships;
use Tests\Support\GroupsFixture;

// What Groups adds to the home page (#396): a person's own waiting request, and the requests they may answer.

beforeEach(fn () => Mail::fake());

it('tells a person their own join request is waiting', function () {
    $team = GroupsFixture::team('Technical', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::resident();
    $request = app(Memberships::class)->ask($sam, $team);

    $this->actingAs($sam)->get('/')
        ->assertSeeHtmlInOrder(['href="/groups/'.$team->id.'"', 'Your request to join Built Environment › Technical is waiting.']);

    app(Memberships::class)->accept($request, GroupsFixture::convenor($team));
    $this->actingAs($sam)->get('/')->assertDontSee('Your request to join');
});

it('lists join requests per group to the group\'s convenor', function () {
    $land = GroupsFixture::focusGroup('Land');
    $pat = GroupsFixture::convenor($land);
    app(Memberships::class)->ask(GroupsFixture::resident(), $land);
    app(Memberships::class)->ask(GroupsFixture::resident(), $land);

    $this->actingAs($pat)->get('/')
        ->assertSee('For your groups and roles')
        ->assertSeeHtmlInOrder(['href="/groups/'.$land->id.'"', 'Land · join requests', '>2<']);
});

it('lists a team\'s join requests to the convenor of its focus group', function () {
    $focus = GroupsFixture::focusGroup('Built Environment');
    $team = GroupsFixture::team('Greywater', $focus);
    $focusConvenor = GroupsFixture::convenor($focus);
    app(Memberships::class)->ask(GroupsFixture::resident(), $team);

    $this->actingAs($focusConvenor)->get('/')
        ->assertSeeHtmlInOrder(['href="/groups/'.$team->id.'"', 'Built Environment › Greywater · join requests', '>1<']);
});

it('lists every group\'s join requests to a holder of manage-any-group-members', function () {
    $land = GroupsFixture::focusGroup('Land');
    $social = GroupsFixture::focusGroup('Social');
    app(Memberships::class)->ask(GroupsFixture::resident(), $land);
    app(Memberships::class)->ask(GroupsFixture::resident(), $social);
    GroupsFixture::focusGroup('Quiet');

    $this->actingAs(GroupsFixture::officer())->get('/')
        ->assertSeeHtmlInOrder(['Land · join requests', 'Social · join requests'])
        ->assertDontSee('Quiet · join requests');
});

it('shows nothing to a member who may not answer requests', function () {
    $land = GroupsFixture::focusGroup('Land');
    app(Memberships::class)->ask(GroupsFixture::resident(), $land);

    $this->actingAs(GroupsFixture::member($land))->get('/')
        ->assertDontSee('join requests')
        ->assertDontSee('For your groups and roles');
});
