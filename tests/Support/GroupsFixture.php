<?php

namespace Tests\Support;

use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Tree\GroupTree;

/**
 * Groups for the modules' tests, made the way the tree allows them (#366): the Coordination Committee at
 * the top, focus groups under it, teams under it or under a focus group. Shared, like WorkHoursRulesFixture.
 */
final class GroupsFixture
{
    /** The Coordination Committee, made on the first call and found after that. */
    public static function committee(): Group
    {
        return Group::current()->where('kind', 'committee')->first()
            ?? app(GroupTree::class)->add('committee', 'Coordination Committee', null);
    }

    public static function focusGroup(string $name): Group
    {
        return app(GroupTree::class)->add('focus_group', $name, self::committee()->id);
    }

    public static function team(string $name, Group $parent): Group
    {
        return app(GroupTree::class)->add('team', $name, $parent->id);
    }

    /** Someone who may manage groups: in the given access group (the Admin Team unless said). */
    public static function officer(string $accessGroup = 'admin-team'): Contact
    {
        return Contact::factory()->inGroup($accessGroup)->create(['details_confirmed_at' => now()]);
    }

    /**
     * An officer whose access group (the Admin Team) has lost the given abilities, for a test of what the rest
     * still allow. Every Admin Team member in the test loses them too.
     */
    public static function officerWithout(string ...$abilities): Contact
    {
        $officer = self::officer();
        $group = AccessGroup::query()->where('key', 'admin-team')->sole();
        foreach ($abilities as $ability) {
            $group->untick($ability, $officer, 'A test of what the other abilities allow');
        }

        return $officer;
    }

    /** An ordinary resident, in the residents access group. */
    public static function resident(): Contact
    {
        return Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    }

    /**
     * A current member of the group (a new resident unless given), from $from (today unless given) and up to
     * $until when it has ended. Written straight through the model, so a test may date it before the group was
     * added; Members\Memberships is what the site uses.
     */
    public static function member(Group $group, ?Contact $person = null, ?string $from = null, ?string $until = null): Contact
    {
        $person ??= self::resident();
        GroupMembership::factory()->create([
            'contact_id' => $person->id,
            'group_id' => $group->id,
            'state' => MembershipState::Current,
            'from_date' => $from ?? BendDate::todayString(),
            'until_date' => $until,
            'accepted_at' => now(),
        ]);

        return $person;
    }

    /** A convenor of the group (a new resident unless given) from $from (today unless given), a member from then too unless one already. */
    public static function convenor(Group $group, ?Contact $person = null, ?string $from = null): Contact
    {
        $person ??= self::resident();
        $from ??= BendDate::todayString();
        if (! GroupMembership::open()->where('contact_id', $person->id)->where('group_id', $group->id)->exists()) {
            self::member($group, $person, $from);
        }
        GroupRole::factory()->create(['contact_id' => $person->id, 'group_id' => $group->id, 'role' => Role::Convenor, 'from_date' => $from]);

        return $person;
    }
}
