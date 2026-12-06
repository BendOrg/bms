<?php

namespace Modules\Register\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;

/**
 * @extends Factory<CarerLink>
 */
class CarerLinkFactory extends Factory
{
    protected $model = CarerLink::class;

    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'carer_contact_id' => Contact::factory(),
            'from' => '2020-01-01',
        ];
    }
}
