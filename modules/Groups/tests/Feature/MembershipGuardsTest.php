<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Groups\Members\GroupMemberships;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Tests\Support\GroupsFixture;

// Ending a role holder's membership ends their roles with it, so only someone who may end roles does it,
// whichever page asks (#367). The contact page's ticks leave the committee alone and answer a waiting request.

const MG_HOLDS_A_ROLE = 'They have a role in this group. An officer has to end that role first.';

/** The validation message the call stops with, by field. */
function mgRefusal(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return array_map(fn (array $messages) => $messages[0], $e->errors());
    }

    return [];
}

it('refuses to end a role holder\'s membership for anyone who may not end roles, whoever calls it', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $convenor = GroupsFixture::convenor($team);
    $fellow = GroupsFixture::convenor($team);
    $membership = GroupMembership::open()->where('contact_id', $fellow->id)->sole();
    $manager = GroupsFixture::officerWithout('manage-group-roles');

    expect(mgRefusal(fn () => app(Memberships::class)->end($membership, $convenor)))->toBe(['membership' => MG_HOLDS_A_ROLE])
        ->and(mgRefusal(fn () => app(GroupMemberships::class)->sync($fellow, [], $manager)))->toBe(['membership' => MG_HOLDS_A_ROLE])
        ->and($membership->fresh()->until_date)->toBeNull()
        ->and(GroupRole::open()->where('contact_id', $fellow->id)->exists())->toBeTrue();

    app(GroupMemberships::class)->sync($fellow, [], GroupsFixture::officer('finance-team'));

    expect($membership->fresh()->until_date)->not->toBeNull()
        ->and(GroupRole::open()->where('contact_id', $fellow->id)->exists())->toBeFalse();
});

it('ends a plain member\'s membership for whoever manages the group\'s members', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $convenor = GroupsFixture::convenor($team);
    $sam = GroupsFixture::member($team);

    app(Memberships::class)->end(GroupMembership::open()->where('contact_id', $sam->id)->sole(), $convenor);

    expect(GroupMemberships::groupIds($sam))->toBe([]);
});

it('leaves the committee out of the ticks: a seat holder keeps their seat, and a tick for it is ignored', function () {
    $cc = GroupsFixture::committee();
    $officer = GroupsFixture::officer();
    $treasurer = GroupsFixture::resident();
    app(Roles::class)->give($treasurer, $cc, Role::Treasurer, $officer);
    $plain = GroupsFixture::resident();

    app(GroupMemberships::class)->sync($treasurer, [], $officer);
    app(GroupMemberships::class)->sync($plain, [$cc->id], $officer);

    expect(GroupMemberships::groupIds($treasurer))->toBe([$cc->id])
        ->and(GroupRole::open()->where('contact_id', $treasurer->id)->exists())->toBeTrue()
        ->and(GroupMemberships::groupIds($plain))->toBe([]);
});

it('accepts a waiting request when the group is ticked for the person', function () {
    Mail::fake();
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $sam = GroupsFixture::resident();
    $request = GroupMembership::factory()->create(['contact_id' => $sam->id, 'group_id' => $team->id, 'state' => MembershipState::Requested]);
    $officer = GroupsFixture::officer();

    app(GroupMemberships::class)->sync($sam, [$team->id], $officer);

    $fresh = $request->fresh();
    expect($fresh->state)->toBe(MembershipState::Current)
        ->and($fresh->accepted_by)->toBe($officer->id)
        ->and(GroupMembership::query()->where('contact_id', $sam->id)->count())->toBe(1)
        ->and(GroupMemberships::groupIds($sam))->toBe([$team->id]);
});
