<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Exemption;

class ExemptionFactory extends Factory
{
    protected $model = Exemption::class;

    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'from_date' => '2027-01-01',
            'share' => 0.5,
            'decision_ref' => 'Made-up decision '.fake()->numerify('###'),
        ];
    }
}
