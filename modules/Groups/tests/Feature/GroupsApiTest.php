<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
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

// endAllFor (#367, fix round 1): nothing a leaver held counts past their last day.
it('cuts a membership and a role that end after the leaver\'s last day down to it', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'Australia/Sydney'));
    $orchard = GroupsFixture::team('Orchard', GroupsFixture::focusGroup('Land'));
    $sam = GroupsFixture::member($orchard, Contact::factory()->create(), '2027-01-05', '2027-03-01');
    $role = GroupRole::factory()->create(['contact_id' => $sam->id, 'group_id' => $orchard->id, 'from_date' => '2027-01-05', 'until_date' => '2027-03-01']);
    $membership = GroupMembership::query()->where('contact_id', $sam->id)->sole();
    GroupsFixture::member(GroupsFixture::focusGroup('Social'), $sam, '2026-06-01', '2026-12-31');

    $left = (new Groups)->endAllFor($sam, CarbonImmutable::parse('2027-02-14'));

    $kept = GroupMembership::query()->where('contact_id', $sam->id)->where('group_id', '!=', $orchard->id)->sole();
    expect($left)->toBe([$membership->id])
        ->and($membership->fresh()->until_date->toDateString())->toBe('2027-02-14')
        ->and($role->fresh()->until_date->toDateString())->toBe('2027-02-14')
        ->and($role->fresh()->withdrawn_at)->toBeNull()
        ->and($kept->until_date->toDateString())->toBe('2026-12-31');
});

it('withdraws a leaver\'s role that began after their last day, and ends the one before it', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'Australia/Sydney'));
    $orchard = GroupsFixture::team('Orchard', GroupsFixture::focusGroup('Land'));
    $sam = GroupsFixture::member($orchard, Contact::factory()->create(), '2027-01-05');
    $before = GroupRole::factory()->create(['contact_id' => $sam->id, 'group_id' => $orchard->id, 'from_date' => '2027-01-05', 'until_date' => '2027-01-31']);
    $after = GroupRole::factory()->create(['contact_id' => $sam->id, 'group_id' => $orchard->id, 'from_date' => '2027-02-20']);

    (new Groups)->endAllFor($sam, CarbonImmutable::parse('2027-02-14'));

    expect($after->fresh()->withdrawal_reason)->toBe('Began after they left Bend')
        ->and($after->fresh()->until_date)->toBeNull()
        ->and($before->fresh()->until_date->toDateString())->toBe('2027-01-31')
        ->and($before->fresh()->withdrawn_at)->toBeNull()
        ->and(GroupMembership::query()->where('contact_id', $sam->id)->sole()->until_date->toDateString())->toBe('2027-02-14');
});
