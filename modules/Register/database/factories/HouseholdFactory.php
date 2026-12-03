<?php

namespace Modules\Register\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;

/**
 * @extends Factory<Household>
 */
class HouseholdFactory extends Factory
{
    protected $model = Household::class;

    public function definition(): array
    {
        return [
            'lot_id' => Lot::factory(),
            'label' => (string) fake()->unique()->numberBetween(1, 999999),
        ];
    }
}
