<?php

use Carbon\CarbonImmutable;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Modules\Register\Models\Occupancy;
use Tests\Support\GroupsFixture;
use Tests\Support\PolicyFixture;

// A leaving user and Bend's groups (#142: moved from Core's LoginsTest).

it('shows a leaving user no groups and ignores groups they send', function () {
    $former = Contact::factory()->leavingUser()->create();
    $kept = Group::factory()->create(['name' => 'Made-up kept group']);
    $other = Group::factory()->create(['name' => 'Made-up other group']);
    GroupsFixture::member($kept, $former);
    $membership = GroupMembership::query()->where('contact_id', $former->id)->sole();

    $this->actingAs($former)->get('/me')->assertOk()
        ->assertDontSee("Groups you're part of")->assertDontSee('name="groups_sent"', false)
        ->assertDontSee('Made-up other group');

    $form = ['first_name' => $former->first_name, 'last_name' => $former->last_name, 'email' => $former->email, 'phone' => '0400 000 999'];
    $this->patch('/me', $form + ['groups_sent' => '1', 'groups' => [$other->id]])->assertSessionHasNoErrors();
    $this->post('/me/confirm', $form + ['groups_sent' => '1'])->assertSessionHasNoErrors();

    expect($former->fresh()->phone)->toBe('0400 000 999')
        ->and($membership->fresh()->withdrawn_at)->toBeNull()
        ->and($membership->fresh()->until_date)->toBeNull()
        ->and(GroupMembership::where('contact_id', $former->id)->where('group_id', $other->id)->exists())->toBeFalse();
});

// Review Focus 4 of the groups plan (#367): the job ends memberships and roles on the day they left, not today.
it('ends a leaver\'s memberships and roles on the day they left Bend, so the seat they held is empty', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00', 'Australia/Sydney'));
    $cc = GroupsFixture::committee();
    $orchard = GroupsFixture::team('Orchard', GroupsFixture::focusGroup('Land'));
    $tess = Contact::factory()->inGroup('residents')->create(['first_name' => 'Tess', 'last_name' => 'Treasurer']);
    app(Roles::class)->give($tess, $cc, Role::Treasurer, GroupsFixture::officer());
    GroupsFixture::convenor($orchard, $tess);
    GroupsFixture::member(GroupsFixture::focusGroup('Social'), $tess);
    Occupancy::factory()->create(['contact_id' => $tess->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2027-02-15']);

    $this->travelTo(CarbonImmutable::parse('2027-03-10 02:30', 'Australia/Sydney'));
    StarterGroups::ensureAll();
    PolicyFixture::accept('bms-application', [
        'core.leaving_user_months' => '3', 'core.groups_not_leaving' => 'auditors,bookkeepers', 'core.leaving_grace_days' => '7',
    ], '2026-01-01');
    $this->artisan('register:leavers')->assertExitCode(0);

    $memberships = GroupMembership::query()->where('contact_id', $tess->id)->get();
    $roles = GroupRole::query()->where('contact_id', $tess->id)->get();
    expect($memberships)->toHaveCount(3)->and($roles)->toHaveCount(2)
        ->and($memberships->every(fn (GroupMembership $m) => $m->withdrawn_at === null && $m->until_date->toDateString() === '2027-02-14'))->toBeTrue()
        ->and($roles->every(fn (GroupRole $r) => $r->withdrawn_at === null && $r->until_date->toDateString() === '2027-02-14'))->toBeTrue()
        ->and(app(Groups::class)->isMember($tess->id, $cc))->toBeFalse()
        ->and(app(Groups::class)->convenorIds($orchard))->toBe([])
        ->and(GroupRole::currentOn(CarbonImmutable::parse('2027-03-10'))->where('group_id', $cc->id)->where('role', Role::Treasurer->value)->exists())->toBeFalse()
        ->and(GroupRole::currentOn(CarbonImmutable::parse('2027-02-14'))->where('group_id', $cc->id)->where('role', Role::Treasurer->value)->exists())->toBeTrue();
});

it('withdraws a leaver\'s membership that began after their last day, and lists it with the rest', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-20 10:00', 'Australia/Sydney'));
    $orchard = GroupsFixture::team('Orchard', GroupsFixture::focusGroup('Land'));
    $sam = GroupsFixture::member($orchard, Contact::factory()->inGroup('residents')->create());
    Occupancy::factory()->create(['contact_id' => $sam->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2027-02-15']);

    $this->travelTo(CarbonImmutable::parse('2027-03-10 02:30', 'Australia/Sydney'));
    StarterGroups::ensureAll();
    PolicyFixture::accept('bms-application', [
        'core.leaving_user_months' => '3', 'core.groups_not_leaving' => 'auditors,bookkeepers', 'core.leaving_grace_days' => '7',
    ], '2026-01-01');
    $this->artisan('register:leavers')->assertExitCode(0);

    $membership = GroupMembership::query()->where('contact_id', $sam->id)->sole();
    expect($membership->withdrawal_reason)->toBe('Began after they left Bend')->and($membership->until_date)->toBeNull();
});
