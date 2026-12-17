<?php

namespace Modules\Core\Access;

use Modules\Core\CoreServiceProvider;

/**
 * Core's abilities. Which access groups hold them is kept in BMS, not here; the starter ticks only say
 * which of the starter groups hold them when a new BMS makes its groups.
 */
class CoreAbilities
{
    public static function register(AbilityRegistry $registry): void
    {
        $registry->add(
            new AbilityDefinition('view-audit', CoreServiceProvider::KEY, 'See the audit trail', 'Read every change BMS has recorded, who made it and when.', false),
            new AbilityDefinition('view-modules', CoreServiceProvider::KEY, 'See the modules', 'See which modules are switched on, and the history of switching them.', false),
            new AbilityDefinition('switch-modules', CoreServiceProvider::KEY, 'Switch modules on and off', 'Switch a whole module, such as work hours, on or off for everyone.', true, requires: ['view-modules']),
            new AbilityDefinition('see-policies', CoreServiceProvider::KEY, 'See the policies', 'Read the policies, their versions and their settings.', false),
            new AbilityDefinition('draft-policies', CoreServiceProvider::KEY, 'Draft policy versions', 'Write a new version of a policy, with its settings, for someone else to review.', true, requires: ['see-policies']),
            new AbilityDefinition('review-policies', CoreServiceProvider::KEY, 'Review policy versions', 'Accept or reject a draft version someone else wrote.', true, requires: ['see-policies']),
            new AbilityDefinition('manage-ip-blocks', CoreServiceProvider::KEY, 'Lift blocked addresses', 'See the internet addresses blocked after failed log-ins, and lift a block early.', true),
            new AbilityDefinition('view-access-groups', CoreServiceProvider::KEY, 'See the access groups', 'See the access groups, what each may do, and who is in them.', false),
            new AbilityDefinition('manage-group-members', CoreServiceProvider::KEY, 'Add and remove group members', 'Put people into any access group, or take them out of one.', true, requires: ['view-access-groups']),
            new AbilityDefinition('remove-personal-data', CoreServiceProvider::KEY, 'Remove a person\'s data', 'Record a request to remove a person\'s data, prepare it, or confirm one someone else prepared.', true, requires: ['view-removals']),
            new AbilityDefinition('confirm-bills-settled', CoreServiceProvider::KEY, 'Say a person\'s bills are settled', 'Record that every bill of a person whose data is to be removed is paid or written off.', true, requires: ['view-removals']),
            new AbilityDefinition('view-removals', CoreServiceProvider::KEY, 'See the removal requests', 'See the requests to remove people\'s data and where each stands.', false),
            new AbilityDefinition('edit-my-details', CoreServiceProvider::KEY, 'Change my own details', 'Change one\'s own details, groups and stays on My details, and those of a person one looks after.', true, selfService: true),
        );

        $registry->starterTicks([
            'view-audit' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::AUDITORS],
            'view-modules' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::AUDITORS],
            'switch-modules' => [StarterGroups::FINANCE],
            'see-policies' => [StarterGroups::FINANCE, StarterGroups::BOOKKEEPERS, StarterGroups::AUDITORS, StarterGroups::ADMIN],
            'draft-policies' => [StarterGroups::FINANCE],
            'review-policies' => [StarterGroups::ADMIN, StarterGroups::FINANCE],
            'manage-ip-blocks' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'view-access-groups' => [StarterGroups::FINANCE, StarterGroups::ADMIN, StarterGroups::BOOKKEEPERS, StarterGroups::AUDITORS],
            'manage-group-members' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'edit-my-details' => StarterGroups::TAKING_PART,
            'remove-personal-data' => [StarterGroups::ADMIN],
            'confirm-bills-settled' => [StarterGroups::FINANCE],
            'view-removals' => [StarterGroups::ADMIN, StarterGroups::FINANCE, StarterGroups::AUDITORS],
        ]);
    }
}
