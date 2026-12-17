<?php

use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\Lot;

$matrix = [
    'view-register' => ['finance-team', 'bookkeepers', 'admin-team', 'convenors', 'auditors'],
    'view-roll' => ['admin-team', 'finance-team', 'auditors'],
    'manage-own-tenancies' => ['residents'],
    'record-own-move-out' => ['residents'],
    'edit-register' => ['finance-team', 'admin-team'],
    'manage-groups' => ['finance-team', 'admin-team'],
    'record-signatures' => ['finance-team', 'admin-team'],
    'view-contacts' => ['finance-team', 'bookkeepers', 'admin-team', 'auditors'],
    'add-contacts' => ['finance-team', 'admin-team'],
    'view-final-accounts' => ['finance-team', 'bookkeepers', 'auditors'],
    'mark-final-accounts' => ['finance-team', 'bookkeepers'],
];

it('gives each register ability to exactly the starter groups the map names, and every one to a system admin', function () use ($matrix) {
    // Each starter group, a system admin in no group, a leaving user and a contact with no log-in.
    $people = [
        ...array_map(fn (string $group) => [$group, Contact::factory()->inGroup($group)->create()],
            ['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors']),
        ['system-admin', Contact::factory()->systemAdmin()->create()],
        ['leaving-user', Contact::factory()->leavingUser()->create()],
        ['none', Contact::factory()->withoutLogin()->create(['email' => 'none@example.test'])],
    ];
    foreach ($matrix as $gate => $allowed) {
        foreach ($people as [$who, $user]) {
            expect(Gate::forUser($user)->allows($gate))
                ->toBe($who === 'system-admin' || in_array($who, $allowed, true), "$gate for {$who}");
        }
    }
});

it('lets anyone see their own person, and the roll viewers see everyone', function () {
    $neighbour = Contact::factory()->inGroup('residents')->create();
    $own = $neighbour;
    $other = Contact::factory()->create();
    $secretary = Contact::factory()->inGroup('admin-team')->create();
    $sitter = Contact::factory()->inGroup('house-sitters')->create();

    expect(Gate::forUser($neighbour)->allows('see-person', $own))->toBeTrue()
        ->and(Gate::forUser($neighbour)->allows('see-person', $other))->toBeFalse()
        ->and(Gate::forUser($sitter)->allows('see-person', $other))->toBeFalse()
        ->and(Gate::forUser($secretary)->allows('see-person', $other))->toBeTrue();
});

it('does not let a withdrawn carer or a withdrawn cared-for person grant see-person', function () {
    $user = Contact::factory()->inGroup('residents')->create();
    $carer = $user;
    $child = Contact::factory()->caredForBy($carer)->create();

    expect(Gate::forUser($user)->allows('see-person', $child))->toBeTrue();

    $child->withdraw('Entered by mistake');
    expect(Gate::forUser($user->fresh())->allows('see-person', $child->fresh()))->toBeFalse();

    $user2 = Contact::factory()->inGroup('residents')->create();
    $carer2 = $user2;
    $child2 = Contact::factory()->caredForBy($carer2)->create();
    $carer2->withdraw('Entered by mistake');

    expect(Gate::forUser($user2->fresh())->allows('see-person', $child2->fresh()))->toBeFalse();
});

it('labels the owner tenancy ability for every role', function () {
    $ability = app(AbilityRegistry::class)->get('manage-own-tenancies');
    expect($ability->label)->toBe('Move people in and out of a lot you own');
});

// Ticks from before the prerequisites (#190), or put in place another way, may give edit-register without
// view-contacts: the pages that show contact details still check view-contacts themselves.
it('keeps the contact details out of the editing pages for a group that edits the register but may not see contacts', function () {
    $group = AccessGroup::factory()->create(['key' => 'editors-only', 'name' => 'Editors only']);
    foreach (['edit-register', 'view-register'] as $ability) {
        (new AccessGroupAbility)->forceFill(['access_group_id' => $group->id, 'ability' => $ability])->save();
    }
    $editor = Contact::factory()->create();
    $group->addMember($editor, null);
    $person = Contact::factory()->create(['email' => 'made-up@example.test']);
    $lot = Lot::factory()->create();
    $this->actingAs($editor);

    $this->get("/contacts/{$person->id}/edit")->assertForbidden();
    $this->patch("/contacts/{$person->id}/edit", ['first_name' => 'Changed'])->assertForbidden();
    $this->get("/register/lots/{$lot->id}/owners")->assertForbidden();
    $this->get('/owner-changes')->assertForbidden();
});

// The community group pages list people by name, so manage-groups requires view-contacts (#327), and a group
// that holds manage-groups from before without it does not open them.
it('keeps the group pages from a group that manages groups but may not see contacts', function () {
    expect(app(AbilityRegistry::class)->get('manage-groups')->requires)->toBe(['view-contacts']);

    $group = AccessGroup::factory()->create(['key' => 'groups-only', 'name' => 'Groups only']);
    (new AccessGroupAbility)->forceFill(['access_group_id' => $group->id, 'ability' => 'manage-groups'])->save();
    $keeper = Contact::factory()->create();
    $group->addMember($keeper, null);
    $this->actingAs($keeper);

    $this->get('/register/groups')->assertForbidden();
    $this->get('/register/groups/'.Group::factory()->create()->id)->assertForbidden();
});
