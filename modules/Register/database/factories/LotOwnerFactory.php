<?php

namespace Modules\Register\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;

/**
 * @extends Factory<LotOwner>
 */
class LotOwnerFactory extends Factory
{
    protected $model = LotOwner::class;

    public function definition(): array
    {
        return [
            'lot_id' => Lot::factory(),
            'contact_id' => Contact::factory(),
            'owned_from' => '2020-01-01',
        ];
    }
}
