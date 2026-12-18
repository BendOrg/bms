<?php

namespace Tests\Support;

use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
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

    /** An ordinary resident, in the residents access group. */
    public static function resident(): Contact
    {
        return Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    }
}
