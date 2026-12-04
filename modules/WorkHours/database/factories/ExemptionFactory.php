<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Register\Models\Person;
use Modules\WorkHours\Models\Exemption;

class ExemptionFactory extends Factory
{
    protected $model = Exemption::class;

    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'from_date' => '2027-01-01',
            'share' => 0.5,
            'decision_ref' => 'Made-up decision '.fake()->numerify('###'),
        ];
    }
}
