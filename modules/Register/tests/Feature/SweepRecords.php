<?php

namespace Modules\Register\tests\Feature;

use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Models\PolicySignature;
use Tests\Support\SweepFixtures;

/**
 * The register's records for the route sweep. The actor lives in the household as a visitor.
 */
final class SweepRecords implements SweepFixtures
{
    public function parameters(Contact $actor, array $earlier): array
    {
        $owner = LotOwner::factory()->create();
        $household = Household::factory()->create(['lot_id' => $owner->lot_id]);
        $occupancy = Occupancy::factory()->create(['contact_id' => $actor->id, 'household_id' => $household->id, 'role' => 'visitor']);
        $other = Occupancy::factory()->create(['household_id' => $household->id]);
        $final = new FinalAccount;
        $final->forceFill(['occupancy_id' => $other->id, 'raised_on' => '2027-01-01'])->save();
        $signature = PolicySignature::factory()->create(['household_id' => $household->id]);

        return [
            'communityGroup' => Group::factory()->create()->id,
            'link' => CarerLink::factory()->create()->id,
            'change' => OwnerChange::record(Lot::query()->findOrFail($owner->lot_id), Contact::factory()->create(), 'moved_in')->id,
            'finalAccount' => $final->id,
            'household' => $household->id,
            'agent' => tap((new HouseholdAgent)->forceFill(['household_id' => $household->id, 'applies_from' => '2027-01-01']))->save()->id,
            'row' => ElectricityAgreement::factory()->create(['household_id' => $household->id])->id,
            'owner' => $owner->id,
            'lot' => $owner->lot_id,
            'occupancy' => $occupancy->id,
            'signature' => $signature->id,
        ];
    }

    public function fields(array $parameters): array
    {
        return [];
    }
}
