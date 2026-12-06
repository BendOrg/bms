<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Person;
use Modules\WorkHours\Models\PaperSheet;

class PaperSheetFactory extends Factory
{
    protected $model = PaperSheet::class;

    public function definition(): array
    {
        return [
            'ref' => 'MU-'.fake()->unique()->numerify('#####'),
            'person_id' => Person::factory(),
            'received_date' => '2027-01-15',
            'received_by' => Contact::factory(),
        ];
    }
}
