<?php

namespace Modules\Register\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;

/**
 * @extends Factory<Occupancy>
 */
class OccupancyFactory extends Factory
{
    protected $model = Occupancy::class;

    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'household_id' => Household::factory(),
            'role' => 'owner',
            'moved_in' => '2020-01-01',
        ];
    }
}
