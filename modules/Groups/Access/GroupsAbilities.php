<?php

namespace Modules\Groups\Access;

use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Groups\GroupsServiceProvider;

/** The abilities of Bend's groups. manage-groups kept its key when it moved here from the register (#365). */
class GroupsAbilities
{
    public static function register(AbilityRegistry $registry): void
    {
        $registry->add(
            new AbilityDefinition('manage-groups', GroupsServiceProvider::KEY, 'Manage community groups', 'Add, rename and withdraw focus groups, teams and committees, and name or stand down their convenors.', true,
                // Its pages list everyone who can be named convenor, by name (#327).
                requires: ['view-contacts']),
        );
    }
}
