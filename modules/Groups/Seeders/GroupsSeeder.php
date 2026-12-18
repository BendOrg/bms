<?php

namespace Modules\Groups\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Models\Contact;
use Modules\Core\Seeders\SeedGuard;
use Modules\Groups\Members\JoinNotifier;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Modules\Groups\Tree\GroupTree;
use RuntimeException;

/**
 * Bend's groups with made-up people, so the tree, the group pages and the groups on My details can be tried:
 * the Coordination Committee with its three officers and its representatives (for Land, Social, Technical and a
 * made-up housing association), the focus groups Land, Social and Built Environment, the teams under them and
 * the Finance Team and Energy Resilience under the committee. Built Environment has neither a convenor nor a
 * representative, Greywater is convened by the person who represents Social, and one request to join waits.
 * The group names are Bend's own; every person is made up, taken from Core's seeded log-ins. It is built through
 * the services the pages use, so the seeded shape is one their rules allow. It runs before the register, whose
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
        foreach (['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors'] as $name) {
            if (! $users->has("{$name}@example.test")) {
                throw new RuntimeException("Run CoreSeeder first: {$name}@example.test is missing.");
            }
        }
        $person = fn (string $key): Contact => $users["{$key}@example.test"];

        $tree = new GroupTree;
        $committee = $tree->add('committee', 'Coordination Committee', null);
        $land = $tree->add('focus_group', 'Land', $committee->id);
        $social = $tree->add('focus_group', 'Social', $committee->id);
        $built = $tree->add('focus_group', 'Built Environment', $committee->id);
        $tree->add('team', 'Neighbourhood House', $social->id);
        $technical = $tree->add('team', 'Technical', $built->id);
        $greywater = $tree->add('team', 'Greywater', $built->id);
        $tree->add('team', 'Fire systems', $built->id);
        $careOfGround = $tree->add('team', 'Care of Ground', $built->id);
        $tree->add('team', 'Finance Team', $committee->id);
        $tree->add('team', 'Energy Resilience', $committee->id);

        // A made-up housing association for a representative to speak for: an organisation contact, with no log-in.
        $association = new Contact;
        $association->organisation_name = 'Made-up Housing Association';
        $association->first_name = 'Made-up';
        $association->last_name = 'Association Contact';
        $association->email = 'housing.association@example.test';
        $association->password = null;
        $association->phone = '0400 000 900';
        $association->details_confirmed_at = now();
        $association->save();

        // The same services as the pages, but a request to join sends no mail: these people are made up.
        $memberships = new Memberships(new class extends JoinNotifier
        {
            public function __construct() {}

            public function requested(GroupMembership $request): void {}

            public function answered(GroupMembership $request, bool $accepted): void {}
        });
        $roles = new Roles($memberships);
        $by = $person('admin-team');

        $roles->give($person('convenors'), $committee, Role::Facilitator, $by);
        $roles->give($person('admin-team'), $committee, Role::Secretary, $by);
        $roles->give($person('finance-team'), $committee, Role::Treasurer, $by);

        $roles->give($person('residents'), $committee, Role::Representative, $by, null, $land);
        $roles->give($person('house-sitters'), $committee, Role::Representative, $by, null, $social);
        $roles->give($person('bookkeepers'), $committee, Role::Representative, $by, null, $technical);
        $roles->give($person('convenors'), $committee, Role::Representative, $by, null, null, $association);

        // Land and Social have convenors of their own; Built Environment has none, and its teams ask the people above.
        $roles->give($person('residents'), $land, Role::Convenor, $by);
        $roles->give($person('finance-team'), $social, Role::Convenor, $by);
        $roles->give($person('house-sitters'), $greywater, Role::Convenor, $by);
        $roles->give($person('bookkeepers'), $technical, Role::Convenor, $by);

        $memberships->add($person('auditors'), $technical, $by);
        $memberships->ask($person('auditors'), $careOfGround);
    }
}
