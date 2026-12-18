<?php

use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;

// What other modules read about Bend's groups (#132), from Groups' Api since the move (#365).

it('gives the current groups by label and their convenors', function () {
    $parent = Group::factory()->create(['name' => 'Made-up Land']);
    $child = Group::factory()->create(['name' => 'Made-up Bees', 'parent_id' => $parent->id]);
    Group::factory()->create(['name' => 'Made-up Gone'])->withdraw('Folded');
    $convenor = Contact::factory()->create();
    GroupMembership::factory()->create(['group_id' => $child->id, 'contact_id' => $convenor->id, 'group_role' => 'convenor']);
    GroupMembership::factory()->create(['group_id' => $child->id, 'group_role' => 'member']);

    $groups = new Groups;

    expect($groups->current()->map(fn (Group $g) => $g->label())->all())->toBe(['Made-up Land', 'Made-up Land › Made-up Bees'])
        ->and($groups->convenorIds($child))->toBe([$convenor->id])
        ->and($groups->convenes($convenor->id, $child))->toBeTrue()
        ->and($groups->convenes($convenor->id, $parent))->toBeFalse();
});
