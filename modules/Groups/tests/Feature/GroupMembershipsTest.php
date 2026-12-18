<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Tests\Support\GroupsFixture;

// A person's memberships of Bend's groups: the relation Groups adds to Core's contact, and the listener that
// withdraws them when Core withdraws the contact (#365). The blocker on removing a role holder's data is in RolesTest.

it('lists only the memberships current today and labels groups with their parent', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $parent = Group::factory()->create(['kind' => 'focus_group', 'name' => 'Gardens']);
    $child = Group::factory()->create(['kind' => 'team', 'name' => 'Compost', 'parent_id' => $parent->id]);
    $person = Contact::factory()->create();

    GroupsFixture::member($parent, $person);
    GroupsFixture::member($child, $person, from: '2026-01-01', until: '2027-01-19');
    GroupMembership::factory()->create(['contact_id' => $person->id, 'group_id' => $child->id])->withdraw('Typed in the wrong group');
    $kept = GroupMembership::query()->where('group_id', $parent->id)->sole();

    expect($child->label())->toBe('Gardens › Compost')
        ->and($parent->label())->toBe('Gardens')
        ->and($person->memberships->pluck('id')->all())->toBe([$kept->id]);
});

it('withdraws the group memberships of a contact withdrawn in Core, through Groups\' listener', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $person = Contact::factory()->withoutLogin()->create();
    $m = GroupMembership::factory()->create(['contact_id' => $person->id, 'group_id' => Group::factory()->create()->id]);
    $ended = GroupMembership::factory()->create(['contact_id' => $person->id, 'until_date' => now()->toDateString()]);

    $person->withdraw('Typed twice');

    expect($m->fresh()->withdrawn_at)->not->toBeNull()
        ->and($m->fresh()->withdrawal_reason)->toBe('Person withdrawn: Typed twice')
        ->and($ended->fresh()->withdrawal_reason)->toBe('Person withdrawn: Typed twice');
});
