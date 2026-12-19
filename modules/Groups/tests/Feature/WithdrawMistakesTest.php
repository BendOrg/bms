<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Tests\Support\GroupsFixture;

// A membership or role entered by mistake is withdrawn with a reason, and then it never counted (#367, design
// anti-goal 4). Withdrawing is not ending: an ended one keeps its dates and counted on them.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
});

it('withdraws a membership entered by mistake, with a reason, and it counts on no day', function () {
    $convenor = GroupsFixture::convenor($this->team);
    $sam = GroupsFixture::member($this->team, from: '2027-01-05');
    $membership = GroupMembership::open()->where('contact_id', $sam->id)->sole();
    $this->actingAs($convenor);

    $this->post(route('groups.memberships.withdraw', $membership, false), ['reason' => '  '])->assertSessionHasErrors(['reason' => 'Give a reason for withdrawing it.']);
    expect($membership->fresh()->withdrawn_at)->toBeNull();

    $this->post(route('groups.memberships.withdraw', $membership, false), ['reason' => 'Added to the wrong team'])
        ->assertRedirect(route('groups.show', $this->team->id, false))->assertSessionHasNoErrors();

    $fresh = $membership->fresh();
    expect($fresh->withdrawn_at)->not->toBeNull()
        ->and($fresh->withdrawal_reason)->toBe('Added to the wrong team')
        ->and($fresh->withdrawn_by)->toBe($convenor->id)
        ->and($fresh->until_date)->toBeNull()
        ->and(GroupMembership::currentOn(CarbonImmutable::parse('2027-01-10'))->whereKey($membership->id)->exists())->toBeFalse()
        ->and(app(Groups::class)->isMember($sam->id, $this->team))->toBeFalse()
        ->and(app(Groups::class)->memberIds($this->team))->toBe([$convenor->id])
        ->and(AuditEntry::query()->where('subject_type', GroupMembership::class)->where('action', 'withdraw')->count())->toBe(1);
    $this->post(route('groups.memberships.withdraw', $membership, false), ['reason' => 'Again'])
        ->assertSessionHasErrors(['membership' => 'This membership was withdrawn.']);
});

it('refuses to withdraw the membership of someone who holds a role from it, until the role is withdrawn', function () {
    $officer = GroupsFixture::officer();
    $pat = GroupsFixture::resident();
    $role = app(Roles::class)->give($pat, $this->team, Role::Convenor, $officer);
    $membership = GroupMembership::open()->where('contact_id', $pat->id)->sole();
    $this->actingAs($officer);

    $this->post(route('groups.memberships.withdraw', $membership, false), ['reason' => 'A mistake'])
        ->assertSessionHasErrors(['membership' => 'They hold or held a role in this group as this member. Withdraw the role first.']);
    expect($membership->fresh()->withdrawn_at)->toBeNull();

    $this->post(route('groups.roles.withdraw', $role, false), ['reason' => 'A mistake'])->assertSessionHasNoErrors();
    $this->post(route('groups.memberships.withdraw', $membership, false), ['reason' => 'A mistake'])->assertSessionHasNoErrors();
    expect($membership->fresh()->withdrawn_at)->not->toBeNull();
});

it('withdraws a role given by mistake, with a reason, and it counts on no day while the membership stays', function () {
    $officer = GroupsFixture::officer();
    $pat = GroupsFixture::resident();
    $role = app(Roles::class)->give($pat, $this->team, Role::Convenor, $officer);
    $this->actingAs($officer);

    $this->post(route('groups.roles.withdraw', $role, false), ['reason' => ''])->assertSessionHasErrors(['reason' => 'Give a reason for withdrawing it.']);
    $this->post(route('groups.roles.withdraw', $role, false), ['reason' => 'Given to the wrong person'])
        ->assertRedirect(route('groups.show', $this->team->id, false))->assertSessionHasNoErrors();

    $fresh = $role->fresh();
    expect($fresh->withdrawn_at)->not->toBeNull()
        ->and($fresh->withdrawal_reason)->toBe('Given to the wrong person')
        ->and(GroupRole::currentOn(CarbonImmutable::parse('2027-01-20'))->whereKey($role->id)->exists())->toBeFalse()
        ->and(app(Groups::class)->convenes($pat->id, $this->team))->toBeFalse()
        ->and(app(Groups::class)->isMember($pat->id, $this->team))->toBeTrue()
        ->and(AuditEntry::query()->where('subject_type', GroupRole::class)->where('action', 'withdraw')->count())->toBe(1);
    $this->post(route('groups.roles.withdraw', $role, false), ['reason' => 'Again'])->assertSessionHasErrors(['role' => 'This role was withdrawn.']);
});

it('offers the withdraw controls only to those who may use them', function () {
    $convenor = GroupsFixture::convenor($this->team);
    $sam = GroupsFixture::member($this->team);

    $this->actingAs(GroupsFixture::officer())->get(route('groups.show', $this->team, false))
        ->assertSee('action="'.route('groups.memberships.withdraw', GroupMembership::open()->where('contact_id', $sam->id)->sole(), false).'"', false)
        ->assertSee('action="'.route('groups.roles.withdraw', GroupRole::query()->sole(), false).'"', false);
    $this->actingAs($convenor)->get(route('groups.show', $this->team, false))
        ->assertSee('groups/memberships/', false)->assertDontSee('groups/roles/', false);
    $this->actingAs(GroupsFixture::resident())->get(route('groups.show', $this->team, false))
        ->assertDontSee('data-dialog-open="withdraw-', false);
});

it('gives an auditor and a resident a 403 on withdrawing a membership or a role', function (string $who) {
    $pat = GroupsFixture::convenor($this->team);
    $membership = GroupMembership::open()->where('contact_id', $pat->id)->sole();
    $role = GroupRole::query()->sole();
    $this->actingAs($who === 'auditors' ? Contact::factory()->inGroup('auditors')->create() : GroupsFixture::resident());

    $this->post(route('groups.memberships.withdraw', $membership, false), ['reason' => 'A mistake'])->assertForbidden();
    $this->post(route('groups.roles.withdraw', $role, false), ['reason' => 'A mistake'])->assertForbidden();
    expect($membership->fresh()->withdrawn_at)->toBeNull()->and($role->fresh()->withdrawn_at)->toBeNull();
})->with(['auditors', 'residents']);

it('asks for the reason and the last day in pop-ups, and opens a refused one again', function () {
    $officer = GroupsFixture::officer();
    $pat = GroupsFixture::resident();
    $role = app(Roles::class)->give($pat, $this->team, Role::Convenor, $officer);
    $withdraw = 'withdraw-'.substr(md5(route('groups.roles.withdraw', $role, false)), 0, 12);
    $page = route('groups.show', $this->team, false);

    $html = $this->actingAs($officer)->get($page)->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"end-role-{$role->id}\"")
        ->and($html)->toContain("data-dialog-open=\"{$withdraw}\"")
        ->and($html)->toContain('<dialog id="'.$withdraw.'"')
        ->and(Str::before($html, '<dialog'))->not->toContain('name="until"');

    $this->followingRedirects()->from($page)
        ->post(route('groups.roles.withdraw', $role, false), ['reason' => '', 'dialog' => $withdraw])
        ->assertOk()
        ->assertSee("<dialog id=\"{$withdraw}\" data-open-on-load", false)
        ->assertSee('Give a reason for withdrawing it.');
});
