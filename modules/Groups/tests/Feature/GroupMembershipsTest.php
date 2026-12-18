<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\Blocker;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;

// A person's memberships of Bend's groups: the relation Groups adds to Core's contact, the listener that ends
// them when Core withdraws the contact, and the convenor's blocker on removing their data (#365).

it('lists only current memberships and labels groups with their parent', function () {
    $parent = Group::factory()->create(['kind' => 'focus_group', 'name' => 'Gardens']);
    $child = Group::factory()->create(['kind' => 'team', 'name' => 'Compost', 'parent_id' => $parent->id]);
    $person = Contact::factory()->create();

    $kept = GroupMembership::forceCreate(['contact_id' => $person->id, 'group_id' => $parent->id]);
    $left = GroupMembership::forceCreate(['contact_id' => $person->id, 'group_id' => $child->id, 'group_role' => 'convenor']);
    $left->withdraw('Left the group');

    expect($child->label())->toBe('Gardens › Compost')
        ->and($parent->label())->toBe('Gardens')
        ->and($kept->fresh()->group_role)->toBe('member')
        ->and($person->memberships->pluck('id')->all())->toBe([$kept->id]);
});

it('withdraws the group memberships of a contact withdrawn in Core, through Groups\' listener', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $person = Contact::factory()->withoutLogin()->create();
    $m = GroupMembership::forceCreate(['contact_id' => $person->id, 'group_id' => Group::factory()->create()->id]);

    $person->withdraw('Typed twice');

    expect($m->fresh()->withdrawn_at)->not->toBeNull()
        ->and($m->fresh()->withdrawal_reason)->toBe('Person withdrawn: Typed twice');
});

it('blocks removing the data of a group\'s convenor', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $blockers = fn (Contact $person) => collect(app(PersonalDataRegistry::class)->blockers($person))->keyBy(fn (Blocker $b) => $b->key);
    $membership = GroupMembership::factory()->create(['group_role' => 'convenor']);

    $convenor = $blockers($membership->contact)->get('convenor');
    expect($convenor?->message)->toBe('Convenor of '.$membership->group->label())
        ->and($convenor?->wayThrough)->toBe('Choose another convenor, or stand them down')
        ->and($convenor?->link)->toBe('/groups/'.$membership->group_id);
    expect($blockers(GroupMembership::factory()->create()->contact))->not->toHaveKey('convenor');
});
