<?php

namespace Modules\Groups;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Events\ContactWithdrawn;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleServiceProvider;
use Modules\Core\Pages\Menu;
use Modules\Core\Pages\MenuItem;
use Modules\Core\Pages\PageSlots;
use Modules\Core\Privacy\PersonalData;
use Modules\Core\Security\SecurityConfig;
use Modules\Groups\Access\GroupsAbilities;
use Modules\Groups\Api\GroupWithdrawalChecks;
use Modules\Groups\Members\GroupMemberships;
use Modules\Groups\Members\JoinNotifier;
use Modules\Groups\Members\LeaveGroupsOnWithdrawal;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Pages\HomeLines;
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
        // Memberships from the container carries the notifier, so asking and answering a request send their mail (#369).
        $this->app->bind(Memberships::class, fn ($app) => new Memberships($app->make(JoinNotifier::class)));
    }

    protected function abilities(AbilityRegistry $abilities): void
    {
        GroupsAbilities::register($abilities);
        // Which starter groups hold the groups' abilities when a new BMS makes them (StarterGroups).
        $abilities->starterTicks([
            // The Auditors read the tree too: they see every group's members, which sits on the same page.
            'view-groups' => [...StarterGroups::TAKING_PART, StarterGroups::AUDITORS],
            'view-group-members' => [StarterGroups::FINANCE, StarterGroups::ADMIN, StarterGroups::AUDITORS],
            'manage-groups' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'manage-group-roles' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'manage-any-group-members' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
            'manage-convened-group-members' => StarterGroups::TAKING_PART,
            'receive-join-request-emails' => [StarterGroups::FINANCE, StarterGroups::ADMIN],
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

        // Each request mails the convenors, on the queue that also carries the password links (#440).
        RateLimiter::for('group-joins', fn (Request $request) => Limit::perHour(SecurityConfig::intAt('groups.join_requests_per_hour'))->by((string) $request->user()?->getAuthIdentifier()));

        $this->app->make(HomeLines::class)->register($this->app->make(PageSlots::class));

        // Between My details (40) and Work hours (50).
        $this->app->make(Menu::class)->add(null,
            new MenuItem(self::KEY, 'Groups', 'groups.index', 'view-groups', pattern: 'groups.*', order: 45),
        );
    }
}
