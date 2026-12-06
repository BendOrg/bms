<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\PaperSheet;

class PaperSheetFactory extends Factory
{
    protected $model = PaperSheet::class;

    public function definition(): array
    {
        return [
            'ref' => 'MU-'.fake()->unique()->numerify('#####'),
            'contact_id' => Contact::factory(),
            'received_date' => '2027-01-15',
            'received_by' => Contact::factory(),
        ];
    }
}
