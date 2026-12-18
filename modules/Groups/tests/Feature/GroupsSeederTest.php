<?php

use Modules\Core\Seeders\CoreSeeder;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Seeders\GroupsSeeder;

beforeEach(function () {
    config(['bms.seed_password' => 'made-up-seed-pass']);
    $this->seed(CoreSeeder::class);
});

it('seeds two made-up groups, each with a convenor, from Core\'s log-ins', function () {
    $this->seed(GroupsSeeder::class);

    expect(Group::query()->orderBy('name')->pluck('name')->all())->toBe(['Made-up Finance Committee', 'Made-up Gardening'])
        ->and(GroupMembership::current()->where('group_role', 'convenor')->count())->toBe(2)
        ->and(GroupMembership::current()->count())->toBe(5)
        ->and(GroupMembership::query()->with('contact')->get()->every(fn (GroupMembership $m) => str_ends_with((string) $m->contact->email, '@example.test')))->toBeTrue();
});

it('runs twice without adding the groups again', function () {
    $this->seed(GroupsSeeder::class);
    $this->seed(GroupsSeeder::class);

    expect(Group::count())->toBe(2)->and(GroupMembership::count())->toBe(5);
});

it('refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new GroupsSeeder)->run())->toThrow(RuntimeException::class, 'production');
    expect(Group::count())->toBe(0);
});
