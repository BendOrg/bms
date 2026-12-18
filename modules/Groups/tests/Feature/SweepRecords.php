<?php

namespace Modules\Groups\tests\Feature;

use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Tests\Support\SweepFixtures;

/**
 * The groups' records for the route sweep: a group for {communityGroup}. The convenor routes' {contact} is
 * Core's record.
 */
final class SweepRecords implements SweepFixtures
{
    public function parameters(Contact $actor, array $earlier): array
    {
        return [
            'communityGroup' => Group::factory()->create()->id,
            'membership' => GroupMembership::factory()->create()->id,
            'role' => GroupRole::factory()->create()->id,
        ];
    }

    public function fields(array $parameters): array
    {
        return [];
    }
}
