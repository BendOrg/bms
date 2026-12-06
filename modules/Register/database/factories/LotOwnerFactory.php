<?php

namespace Modules\Register\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Organisation;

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
            'organisation_id' => null,
            'owned_from' => '2020-01-01',
        ];
    }

    public function forOrganisation(Organisation $organisation): static
    {
        return $this->state(['contact_id' => null, 'organisation_id' => $organisation->id]);
    }
}
