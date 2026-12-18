<?php

namespace Modules\Groups\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;

/** @extends Factory<GroupMembership> a current membership from today */
class GroupMembershipFactory extends Factory
{
    protected $model = GroupMembership::class;

    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'group_id' => Group::factory(),
            'state' => MembershipState::Current,
            'from_date' => BendDate::todayString(),
        ];
    }
}
