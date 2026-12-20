<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\OrgDeal;

/**
 * @extends Factory<OrgDeal>
 */
class OrgDealFactory extends Factory
{
    protected $model = OrgDeal::class;

    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory()->organisation(),
            'from_date' => '2027-01-01',
            'pools' => true,
            'decision_ref' => 'Made-up decision '.fake()->numerify('###'),
            'created_by' => Contact::factory(),
        ];
    }
}
