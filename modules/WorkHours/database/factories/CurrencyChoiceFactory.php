<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Register\Models\LotOwner;
use Modules\WorkHours\Models\CurrencyChoice;

/**
 * @extends Factory<CurrencyChoice>
 */
class CurrencyChoiceFactory extends Factory
{
    protected $model = CurrencyChoice::class;

    public function definition(): array
    {
        return [
            'lot_owner_id' => LotOwner::factory(),
            'currency' => 'dollars',
            'effective_from' => '2020-01-01',
        ];
    }
}
