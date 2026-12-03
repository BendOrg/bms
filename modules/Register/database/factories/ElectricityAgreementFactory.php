<?php

namespace Modules\Register\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;

/**
 * @extends Factory<ElectricityAgreement>
 */
class ElectricityAgreementFactory extends Factory
{
    protected $model = ElectricityAgreement::class;

    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'version' => '1.0',
            'signed_on' => '2020-01-01',
        ];
    }
}
