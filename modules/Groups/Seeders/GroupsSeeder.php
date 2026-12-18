<?php

namespace Modules\Groups\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Models\Contact;
use Modules\Core\Seeders\SeedGuard;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use RuntimeException;

/**
 * Two made-up groups, a focus group and a committee, each with a convenor and members from Core's seeded
 * log-ins, so the group pages and the groups on My details can be tried. It runs before the register, whose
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

        $garden = $this->group('focus_group', 'Made-up Gardening');
        $finance = $this->group('committee', 'Made-up Finance Committee');
        $this->join($users['finance-team@example.test'], $finance, 'convenor');
        $this->join($users['admin-team@example.test'], $finance);
        $this->join($users['convenors@example.test'], $garden, 'convenor');
        $this->join($users['residents@example.test'], $garden);
        $this->join($users['house-sitters@example.test'], $garden);
    }

    private function group(string $kind, string $name): Group
    {
        $group = new Group;
        $group->kind = $kind;
        $group->name = $name;
        $group->save();

        return $group;
    }

    private function join(Contact $contact, Group $group, string $role = 'member'): void
    {
        $membership = new GroupMembership;
        $membership->contact_id = $contact->id;
        $membership->group_id = $group->id;
        $membership->group_role = $role;
        $membership->save();
    }
}
