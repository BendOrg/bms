<?php

namespace Modules\Register\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Group;
use Modules\Register\Models\Person;

/**
 * @extends Factory<GroupMembership>
 */
class GroupMembershipFactory extends Factory
{
    protected $model = GroupMembership::class;

    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'group_id' => Group::factory(),
            'group_role' => 'member',
        ];
    }
}
