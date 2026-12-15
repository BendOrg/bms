<?php

namespace Modules\Core\Access;

/**
 * Core's abilities. Which access groups hold them is kept in BMS, not here.
 */
class Abilities
{
    public static function register(AbilityRegistry $registry): void
    {
        $registry->add(
            new AbilityDefinition('view-audit', 'core', 'See the audit trail', 'Read every change BMS has recorded, who made it and when.', false),
            new AbilityDefinition('view-modules', 'core', 'See the modules', 'See which modules are switched on, and the history of switching them.', false),
            new AbilityDefinition('switch-modules', 'core', 'Switch modules on and off', 'Switch a whole module, such as work hours, on or off for everyone.', true),
            new AbilityDefinition('see-policies', 'core', 'See the policies', 'Read the policies, their versions and their settings.', false),
            new AbilityDefinition('draft-policies', 'core', 'Draft policy versions', 'Write a new version of a policy, with its settings, for someone else to review.', true),
            new AbilityDefinition('review-policies', 'core', 'Review policy versions', 'Accept or reject a draft version someone else wrote.', true),
            new AbilityDefinition('manage-ip-blocks', 'core', 'Lift blocked addresses', 'See the internet addresses blocked after failed log-ins, and lift a block early.', true),
            new AbilityDefinition('view-access-groups', 'core', 'See the access groups', 'See the access groups, what each may do, and who is in them.', false),
            new AbilityDefinition('manage-group-members', 'core', 'Add and remove group members', 'Put people into any access group, or take them out of one.', true),
            new AbilityDefinition('remove-personal-data', 'core', 'Remove a person\'s data', 'Record a request to remove a person\'s data, prepare it, or confirm one someone else prepared.', true),
            new AbilityDefinition('confirm-bills-settled', 'core', 'Say a person\'s bills are settled', 'Record that every bill of a person whose data is to be removed is paid or written off.', true),
            new AbilityDefinition('view-removals', 'core', 'See the removal requests', 'See the requests to remove people\'s data and where each stands.', false),
            new AbilityDefinition('edit-my-details', 'core', 'Change my own details', 'Change one\'s own details, groups and stays on My details, and those of a person one looks after.', true, selfService: true),
        );
    }
}
