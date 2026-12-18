<?php

namespace Modules\Groups\Access;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\GroupsServiceProvider;
use Modules\Groups\Models\Group;

/**
 * What a person may do with groups (#368). Roles grant nothing: the code checks an ability together with
 * membership or convenorship, never an access group or a role name (rule 8).
 */
class GroupsAbilities
{
    public static function register(AbilityRegistry $registry): void
    {
        $key = GroupsServiceProvider::KEY;
        $registry->add(
            new AbilityDefinition('view-groups', $key, 'See the groups', 'See the tree of focus groups, teams and the Coordination Committee, and each group\'s role holders.', false, selfService: true),
            new AbilityDefinition('view-group-members', $key, 'See every group\'s members', 'See the members of every group, not only one\'s own.', false),
            new AbilityDefinition('manage-groups', $key, 'Manage community groups', 'Add, rename, move and withdraw focus groups, teams and the Coordination Committee.', true,
                requires: ['view-groups']),
            new AbilityDefinition('manage-group-roles', $key, 'Give and end roles', 'Give and end the roles in a group: the Coordination Committee\'s seats and representatives, and convenors.', true,
                requires: ['view-groups', 'view-group-members']),
            new AbilityDefinition('manage-any-group-members', $key, 'Manage every group\'s members', 'Accept and refuse requests, add people directly and end memberships, in any group.', true,
                requires: ['view-groups', 'view-group-members']),
            new AbilityDefinition('manage-convened-group-members', $key, 'Manage members of groups one convenes', 'The same for a group one convenes, and for the teams under a focus group one convenes.', true, selfService: true,
                requires: ['view-groups']),
            new AbilityDefinition('receive-join-request-emails', $key, 'Get join requests with nobody else to ask', 'Get the email about a request to join a group when it has no convenor left to ask.', false),
            new AbilityDefinition('see-members-of', $key, 'See a group\'s members', 'Whoever sees every group\'s members, whoever manages this group\'s members, and its own members.', false, objectRule: true),
            new AbilityDefinition('manage-members-of', $key, 'Manage a group\'s members', 'Whoever manages every group\'s members, or a convenor of this group or, for a team, of its focus group.', true, objectRule: true),
        );

        Gate::define('manage-members-of', function (Contact $user, Group $group) {
            if ($group->withdrawn_at !== null || $user->withdrawn_at !== null) {
                return false;
            }
            if (Gate::forUser($user)->allows('manage-any-group-members')) {
                return true;
            }
            if (Gate::forUser($user)->denies('manage-convened-group-members')) {
                return false;
            }
            $groups = new Groups;
            if ($groups->convenes($user->id, $group)) {
                return true;
            }
            $parent = $group->kind === 'team' && $group->parent_id !== null ? $groups->find((int) $group->parent_id) : null;

            return $parent !== null && $parent->kind === 'focus_group' && $groups->convenes($user->id, $parent);
        });

        Gate::define('see-members-of', function (Contact $user, Group $group) {
            return Gate::forUser($user)->allows('view-group-members')
                || Gate::forUser($user)->allows('manage-members-of', $group)
                || ($user->withdrawn_at === null && (new Groups)->isMember($user->id, $group));
        });
    }
}
