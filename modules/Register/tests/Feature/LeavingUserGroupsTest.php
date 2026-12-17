<?php

use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;

// A leaving user and Register's groups (#142: moved from Core's LoginsTest).

it('shows a leaving user no groups and ignores groups they send', function () {
    $former = Contact::factory()->leavingUser()->create();
    $kept = Group::factory()->create(['name' => 'Made-up kept group']);
    $other = Group::factory()->create(['name' => 'Made-up other group']);
    $membership = GroupMembership::forceCreate(['contact_id' => $former->id, 'group_id' => $kept->id]);

    $this->actingAs($former)->get('/me')->assertOk()
        ->assertDontSee("Groups you're part of")->assertDontSee('name="groups_sent"', false)
        ->assertDontSee('Made-up other group');

    $form = ['first_name' => $former->first_name, 'last_name' => $former->last_name, 'email' => $former->email, 'phone' => '0400 000 999'];
    $this->patch('/me', $form + ['groups_sent' => '1', 'groups' => [$other->id]])->assertSessionHasNoErrors();
    $this->post('/me/confirm', $form + ['groups_sent' => '1'])->assertSessionHasNoErrors();

    expect($former->fresh()->phone)->toBe('0400 000 999')
        ->and($membership->fresh()->withdrawn_at)->toBeNull()
        ->and(GroupMembership::where('contact_id', $former->id)->where('group_id', $other->id)->exists())->toBeFalse();
});
