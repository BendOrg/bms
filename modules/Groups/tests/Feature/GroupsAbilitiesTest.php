<?php

use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Roles;
use Tests\Support\GroupsFixture;

// The seven abilities of Groups, who holds them on a new BMS, and the two gates on a group's members (#368).

const GROUPS_STARTER_TICKS = [
    'view-groups' => ['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors'],
    'view-group-members' => ['finance-team', 'admin-team', 'auditors'],
    'manage-groups' => ['finance-team', 'admin-team'],
    'manage-group-roles' => ['finance-team', 'admin-team'],
    'manage-any-group-members' => ['finance-team', 'admin-team'],
    'manage-convened-group-members' => ['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters'],
    'receive-join-request-emails' => ['finance-team', 'admin-team'],
];

it('declares the seven abilities with their starter ticks', function () {
    $registry = app(AbilityRegistry::class);
    foreach (GROUPS_STARTER_TICKS as $key => $groups) {
        expect($registry->get($key)?->module)->toBe('groups', $key)
            ->and($registry->starterGroupsOf($key))->toEqualCanonicalizing($groups, $key);
    }
});

it('gives each ability to the starter groups that tick it', function () {
    foreach (GROUPS_STARTER_TICKS as $key => $groups) {
        foreach (['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors'] as $group) {
            expect(Gate::forUser(Contact::factory()->inGroup($group)->create())->allows($key))
                ->toBe(in_array($group, $groups, true), "{$key} for {$group}");
        }
    }
});

it('makes the changing abilities require the view abilities of their pages', function () {
    $registry = app(AbilityRegistry::class);
    expect($registry->get('manage-groups')->requires)->toBe(['view-groups'])
        ->and($registry->get('manage-group-roles')->requires)->toBe(['view-groups', 'view-group-members'])
        ->and($registry->get('manage-any-group-members')->requires)->toBe(['view-groups', 'view-group-members'])
        // The groups pages, not every group's members, which would show them to every resident (design, "Who may do what").
        ->and($registry->get('manage-convened-group-members')->requires)->toBe(['view-groups'])
        ->and($registry->get('manage-convened-group-members')->changes)->toBeTrue()
        ->and($registry->get('view-group-members')->changes)->toBeFalse()
        ->and($registry->get('receive-join-request-emails')->changes)->toBeFalse();
});

it('holds no changing ability for the Auditors', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();
    foreach (app(AbilityRegistry::class)->all() as $ability) {
        if ($ability->module === 'groups' && $ability->changes && ! $ability->objectRule) {
            expect(Gate::forUser($auditor)->allows($ability->key))->toBeFalse($ability->key);
        }
    }
});

it('lets the gate manage-members-of through for a convenor of the group or of its focus group, or the holder of manage-any-group-members', function () {
    $focus = GroupsFixture::focusGroup('Built Environment');
    $team = GroupsFixture::team('Greywater', $focus);
    $other = GroupsFixture::team('Finance', GroupsFixture::committee());
    $teamConvenor = GroupsFixture::convenor($team);
    $focusConvenor = GroupsFixture::convenor($focus);
    $plain = GroupsFixture::member($team);

    expect(Gate::forUser($teamConvenor)->allows('manage-members-of', $team))->toBeTrue()
        ->and(Gate::forUser($teamConvenor)->allows('manage-members-of', $other))->toBeFalse()
        ->and(Gate::forUser($focusConvenor)->allows('manage-members-of', $team))->toBeTrue()
        ->and(Gate::forUser($focusConvenor)->allows('manage-members-of', $other))->toBeFalse()
        ->and(Gate::forUser($plain)->allows('manage-members-of', $team))->toBeFalse()
        ->and(Gate::forUser(GroupsFixture::officer())->allows('manage-members-of', $other))->toBeTrue()
        ->and(Gate::forUser(Contact::factory()->inGroup('auditors')->create())->allows('manage-members-of', $team))->toBeFalse();
});

it('lets the gate see-members-of through for members, managers and holders of view-group-members', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $member = GroupsFixture::member($team);

    expect(Gate::forUser($member)->allows('see-members-of', $team))->toBeTrue()
        ->and(Gate::forUser(GroupsFixture::convenor($team))->allows('see-members-of', $team))->toBeTrue()
        ->and(Gate::forUser(Contact::factory()->inGroup('auditors')->create())->allows('see-members-of', $team))->toBeTrue()
        ->and(Gate::forUser(GroupsFixture::resident())->allows('see-members-of', $team))->toBeFalse();
});

it('ends a person\'s say over members when they stop convening', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $convenor = GroupsFixture::convenor($team, from: now()->subDays(10)->toDateString());
    expect(Gate::forUser($convenor)->allows('manage-members-of', $team))->toBeTrue();

    app(Roles::class)->end(GroupRole::open()->where('contact_id', $convenor->id)->sole(), GroupsFixture::officer(), now()->subDay()->toDateString());
    expect(Gate::forUser($convenor)->allows('manage-members-of', $team))->toBeFalse();
});
