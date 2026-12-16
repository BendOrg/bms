<?php

namespace Modules\Core\tests\Feature;

use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;
use Modules\Core\Models\RemovalRequest;
use Tests\Support\SweepFixtures;

/**
 * Core's records for the route sweep. {key} is filled per route by the sweep itself.
 */
final class SweepRecords implements SweepFixtures
{
    public function parameters(Contact $actor, array $earlier): array
    {
        $block = new IpBlock;
        $block->forceFill(['ip_address' => '203.0.113.9', 'failures' => 10, 'blocked_until' => now()->addHour()])->save();
        $removalPerson = Contact::factory()->create();
        $removal = new RemovalRequest;
        $removal->forceFill(['contact_id' => $removalPerson->id, 'asked_at' => now(), 'asked_how' => 'on_page', 'asked_by' => $removalPerson->id, 'status' => 'asked'])->save();

        return [
            'group' => StarterGroups::ensure('residents')->key,
            'contact' => Contact::factory()->create()->id,
            'block' => $block->id,
            'removal' => $removal->id,
            'key' => null,
            'number' => 1,
            'path' => 'made-up.txt',
            'token' => str_repeat('a', 64),
        ];
    }

    public function fields(array $parameters): array
    {
        return ['reason' => 'Made-up reason', 'login' => 'user', 'email' => 'x@example.test', 'name' => 'Made-up name'];
    }
}
