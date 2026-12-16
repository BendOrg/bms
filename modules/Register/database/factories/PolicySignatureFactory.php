<?php

namespace Modules\Register\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Signatures\PolicySignatures;

/**
 * The signature needs an existing version: pass policy_version_id, or the factory uses the first version
 * of the Electricity Agreement, which it creates (accepted, in effect from 2020-01-01) when there is none.
 */
class PolicySignatureFactory extends Factory
{
    protected $model = PolicySignature::class;

    public function definition(): array
    {
        return [
            'policy_version_id' => fn () => PolicySignatures::electricityAgreement()->versions()->orderBy('number')->first()?->id
                ?? PolicySignatures::firstElectricityVersion('2020-01-01')->id,
            'contact_id' => Contact::factory(),
            'household_id' => Household::factory(),
            'signed_on' => '2020-01-01',
        ];
    }
}
