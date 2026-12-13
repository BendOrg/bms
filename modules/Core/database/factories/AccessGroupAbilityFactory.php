<?php

namespace Modules\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;

/**
 * @extends Factory<AccessGroupAbility>
 */
class AccessGroupAbilityFactory extends Factory
{
    protected $model = AccessGroupAbility::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'access_group_id' => AccessGroup::factory(),
            'ability' => 'view-audit',
            'granted_by' => null,
        ];
    }
}
