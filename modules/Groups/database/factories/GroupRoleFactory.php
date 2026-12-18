<?php

namespace Modules\Groups\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;

/** @extends Factory<GroupRole> a convenor's role from today, without the membership Roles\Roles would add */
class GroupRoleFactory extends Factory
{
    protected $model = GroupRole::class;

    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'group_id' => Group::factory(),
            'role' => Role::Convenor,
            'from_date' => BendDate::todayString(),
        ];
    }
}
