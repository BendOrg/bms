<?php

use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\WorkHours\Models\Project;

// A community group is not withdrawn while a Work hours project under it is open (#326): Work hours says
// so through the register's GroupWithdrawalChecks, so the register never names Work hours.

function gwhManager(): Contact
{
    return Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);
}

it('refuses to withdraw a group while a Work hours project under it is open, and keeps its convenors', function () {
    $group = Group::factory()->create();
    $convenor = GroupMembership::factory()->create(['group_id' => $group->id, 'group_role' => 'convenor']);
    Project::factory()->create(['group_id' => $group->id, 'name' => 'Orchard paths']);

    $this->actingAs(gwhManager())->post("/register/groups/{$group->id}/withdraw", ['reason' => 'Not needed'])
        ->assertSessionHasErrors(['reason' => 'Work hours projects under this group are still open: Orchard paths. Complete or withdraw them first.']);

    expect($group->fresh()->withdrawn_at)->toBeNull()->and($convenor->fresh()->withdrawn_at)->toBeNull();
});

it('withdraws a group whose projects are all completed or withdrawn', function () {
    $group = Group::factory()->create();
    Project::factory()->create(['group_id' => $group->id, 'completed_at' => now()]);
    $withdrawn = Project::factory()->create(['group_id' => $group->id]);
    $withdrawn->withdraw('Typed twice');

    $this->actingAs(gwhManager())->post("/register/groups/{$group->id}/withdraw", ['reason' => 'Not needed'])->assertSessionHasNoErrors();

    expect($group->fresh()->withdrawn_at)->not->toBeNull();
});
