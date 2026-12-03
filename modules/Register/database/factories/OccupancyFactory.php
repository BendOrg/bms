<?php

namespace Modules\Register\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Household;
use Modules\Register\Models\Person;

/**
 * @extends Factory<Occupancy>
 */
class OccupancyFactory extends Factory
{
    protected $model = Occupancy::class;

    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'household_id' => Household::factory(),
            'role' => 'owner',
            'moved_in' => '2020-01-01',
        ];
    }
}
