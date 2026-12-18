<?php

namespace Modules\Groups\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Models\Contact;
use Modules\Core\Seeders\SeedGuard;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Models\Group;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Modules\Groups\Tree\GroupTree;
use RuntimeException;

/**
 * The Coordination Committee with a made-up focus group and a team under it, each with a convenor and members
 * from Core's seeded log-ins, so the group pages and the groups on My details can be tried. It runs before the register, whose
 * made-up residents do not exist yet. Run CoreSeeder first. Skips when groups already exist.
 */
class GroupsSeeder extends Seeder
{
    public function run(): void
    {
        SeedGuard::refuseProduction();

        if (Group::query()->exists()) {
            $this->command?->info('There are groups already; leaving them as they are.');

            return;
        }

        $users = Contact::query()->where('email', 'like', '%@example.test')->get()->keyBy('email');
        foreach (['finance-team', 'admin-team', 'convenors', 'residents', 'house-sitters'] as $name) {
            if (! $users->has("{$name}@example.test")) {
                throw new RuntimeException("Run CoreSeeder first: {$name}@example.test is missing.");
            }
        }

        // Through the tree, so the seeded shape is one its rules allow: the one committee, with a focus group and a team under it.
        $tree = new GroupTree;
        $committee = $tree->add('committee', 'Coordination Committee', null);
        $garden = $tree->add('focus_group', 'Made-up Gardening', $committee->id);
        $finance = $tree->add('team', 'Made-up Finance Team', $committee->id);

        // Through the same services as the pages: a convenor role brings its membership, accepted by the admin.
        $memberships = new Memberships;
        $roles = new Roles($memberships);
        $admin = $users['admin-team@example.test'];
        $roles->give($users['finance-team@example.test'], $finance, Role::Convenor, $admin);
        $memberships->add($admin, $finance, $admin);
        $roles->give($users['convenors@example.test'], $garden, Role::Convenor, $admin);
        $memberships->add($users['residents@example.test'], $garden, $admin);
        $memberships->add($users['house-sitters@example.test'], $garden, $admin);
    }
}
