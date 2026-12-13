<?php

namespace Modules\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;

/**
 * @extends Factory<AccessGroupMember>
 */
class AccessGroupMemberFactory extends Factory
{
    protected $model = AccessGroupMember::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'access_group_id' => AccessGroup::factory(),
            'contact_id' => Contact::factory(),
            'added_by' => null,
        ];
    }
}
