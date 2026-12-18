<?php

use Modules\Core\Seeders\CoreSeeder;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Seeders\GroupsSeeder;

beforeEach(function () {
    config(['bms.seed_password' => 'made-up-seed-pass']);
    $this->seed(CoreSeeder::class);
});

it('seeds a committee with a focus group and a team under it, each with a convenor, from Core\'s log-ins', function () {
    $this->seed(GroupsSeeder::class);

    expect(Group::query()->orderBy('name')->pluck('name')->all())->toBe(['Coordination Committee', 'Made-up Finance Team', 'Made-up Gardening'])
        ->and(Group::query()->where('kind', 'committee')->whereNull('parent_id')->count())->toBe(1)
        ->and(Group::query()->where('kind', '!=', 'committee')->pluck('parent_id')->unique()->all())->toBe([Group::query()->where('kind', 'committee')->value('id')])
        ->and(GroupRole::current()->where('role', Role::Convenor->value)->count())->toBe(2)
        ->and(GroupRole::current()->get()->every(fn (GroupRole $r) => GroupMembership::open()->where('contact_id', $r->contact_id)->where('group_id', $r->group_id)->exists()))->toBeTrue()
        ->and(GroupMembership::current()->count())->toBe(5)
        ->and(GroupMembership::query()->with('contact')->get()->every(fn (GroupMembership $m) => str_ends_with((string) $m->contact->email, '@example.test')))->toBeTrue();
});

it('runs twice without adding the groups again', function () {
    $this->seed(GroupsSeeder::class);
    $this->seed(GroupsSeeder::class);

    expect(Group::count())->toBe(3)->and(GroupMembership::count())->toBe(5)->and(GroupRole::count())->toBe(2);
});

it('refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new GroupsSeeder)->run())->toThrow(RuntimeException::class, 'production');
    expect(Group::count())->toBe(0);
});
