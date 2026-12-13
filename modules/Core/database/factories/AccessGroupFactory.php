<?php

namespace Modules\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\AccessGroup;

/**
 * @extends Factory<AccessGroup>
 */
class AccessGroupFactory extends Factory
{
    protected $model = AccessGroup::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'key' => 'group-'.fake()->unique()->numberBetween(1, 1_000_000),
            'name' => fake()->unique()->words(2, true),
            'description' => fake()->sentence(),
        ];
    }
}
