<?php

namespace Modules\Groups;

use Illuminate\Support\Facades\Event;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Events\ContactWithdrawn;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleServiceProvider;
use Modules\Core\Privacy\PersonalData;
use Modules\Groups\Access\GroupsAbilities;
use Modules\Groups\Api\GroupWithdrawalChecks;
use Modules\Groups\Members\GroupMemberships;
use Modules\Groups\Members\LeaveGroupsOnWithdrawal;
use Modules\Groups\Privacy\GroupsPersonalData;
use Modules\Groups\Seeders\GroupsSeeder;

/**
 * Bend's groups: focus groups, teams and committees, and who belongs to them (#365). A base module like Core
 * and Register, always on: it sits between them, so the register and work hours build on it. It owns the
 * shared noun "groups", so its names carry no prefix but its own.
 */
class GroupsServiceProvider extends ModuleServiceProvider
{
    public const KEY = 'groups';

    protected function definition(): ModuleDefinition
    {
        return new ModuleDefinition(
            key: self::KEY,
            name: 'Groups',
            description: 'Focus groups, teams and committees, and their members',
            owns: [],
            code: 'groups',
            switchable: false,
        );
    }

    protected function registerModule(): void
    {
        // What other modules hang off a group; they add their checks in their providers (#326).
        $this->app->singleton(GroupWithdrawalChecks::class);
    }

    protected function abilities(AbilityRegistry $abilities): void
    {
        GroupsAbilities::register($abilities);
        // Which starter groups hold the groups' abilities when a new BMS makes them (StarterGroups).
        $abilities->starterTicks([
            'manage-groups' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
        ]);
    }

    protected function personalData(): PersonalData
    {
        return new GroupsPersonalData;
    }

    protected function demoSeeder(): string
    {
        return GroupsSeeder::class;
    }

    protected function bootModule(): void
    {
        // What Groups adds to Core's contact: its group memberships.
        Contact::resolveRelationUsing('memberships', GroupMemberships::relation(...));
        // A contact withdrawn in Core leaves Bend's groups (domain events: docs/current-state.md).
        Event::listen(ContactWithdrawn::class, LeaveGroupsOnWithdrawal::class);
    }
}
