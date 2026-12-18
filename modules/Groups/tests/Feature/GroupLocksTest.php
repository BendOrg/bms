<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Tests\Support\GroupsFixture;
use Tests\Support\LockOrder;

// "Check there is none, then add one" holds only when the parent row is locked before the check (#193): a lock
// on a set that may be empty does not stop a second insert. The groups' part of the register's lock tests,
// moved with them (#365).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
});

it('locks the group before checking the convenor, and adds one membership and one convenor role', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]));
    $group = Group::factory()->create();
    $person = Contact::factory()->create();
    $post = fn () => $this->post("/groups/{$group->id}/roles", ['contact_id' => $person->id, 'role' => 'convenor']);

    $sql = LockOrder::queries(fn () => $post()->assertSessionHasNoErrors());
    LockOrder::lockedFirst($sql, 'groups', 'group_memberships');
    LockOrder::lockedFirst($sql, 'groups', 'group_roles');
    $post()->assertSessionHasErrors('role');
    expect(GroupMembership::current()->where('group_id', $group->id)->where('contact_id', $person->id)->count())->toBe(1)
        ->and(GroupRole::current()->where('group_id', $group->id)->where('contact_id', $person->id)->count())->toBe(1);
});

it('keeps one open membership per person and group in the database', function () {
    $membership = GroupMembership::factory()->create();
    $again = ['contact_id' => $membership->contact_id, 'group_id' => $membership->group_id];
    expect(fn () => GroupMembership::factory()->create($again))->toThrow(UniqueConstraintViolationException::class);

    // Once it has ended, or was withdrawn, another may start.
    $membership->endOn(now()->toDateString());
    GroupMembership::factory()->create($again)->withdraw('Typed twice');
    GroupMembership::factory()->create($again);
    expect(GroupMembership::query()->where('contact_id', $membership->contact_id)->count())->toBe(3);
});

it('keeps the names of current groups side by side unique in the database, top-level ones too', function () {
    $first = Group::factory()->create(['name' => 'Garden', 'parent_id' => null]);
    expect(fn () => Group::factory()->create(['name' => 'Garden', 'parent_id' => null]))->toThrow(UniqueConstraintViolationException::class);

    // Within another group the name is free, and a withdrawn group frees it.
    Group::factory()->create(['name' => 'Garden', 'parent_id' => Group::factory()->create(['name' => 'Land'])->id]);
    $first->withdraw('Typed twice');
    Group::factory()->create(['name' => 'Garden', 'parent_id' => null]);
    expect(Group::current()->where('name', 'Garden')->count())->toBe(2);
});

it('answers a name taken at the same moment with the ordinary message', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]));
    $cc = GroupsFixture::committee();
    // The other request's group is added between this request's check and its insert.
    Group::creating(function (Group $g) use ($cc) {
        if ($g->name === 'Bees' && ! Group::query()->where('name', 'Bees')->exists()) {
            DB::table('groups')->insert(['kind' => 'focus_group', 'parent_id' => $cc->id, 'name' => 'Bees', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $this->post('/groups', ['name' => 'Bees', 'kind' => 'focus_group', 'parent_id' => $cc->id])
        ->assertSessionHasErrors(['name' => 'Another current group there already has that name.']);
});
