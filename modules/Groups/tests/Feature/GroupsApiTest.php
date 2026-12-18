<?php

use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Tests\Support\GroupsFixture;

// What other modules read about Bend's groups (#132), from Groups' Api since the move (#365).

it('gives the current groups by label and their convenors', function () {
    $parent = Group::factory()->create(['name' => 'Made-up Land']);
    $child = Group::factory()->create(['name' => 'Made-up Bees', 'parent_id' => $parent->id]);
    Group::factory()->create(['name' => 'Made-up Gone'])->withdraw('Folded');
    $convenor = GroupsFixture::convenor($child, Contact::factory()->create());
    GroupsFixture::member($child, Contact::factory()->create());

    $groups = new Groups;

    expect($groups->current()->map(fn (Group $g) => $g->label())->all())->toBe(['Made-up Land', 'Made-up Land › Made-up Bees'])
        ->and($groups->convenorIds($child))->toBe([$convenor->id])
        ->and($groups->convenes($convenor->id, $child))->toBeTrue()
        ->and($groups->convenes($convenor->id, $parent))->toBeFalse();
});
