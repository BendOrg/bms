<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\tests\Unit\FactsBuilder;

uses(RefreshDatabase::class);

it('names an organisation contact by organisation and person', function () {
    $contact = Contact::factory()->organisation()->create(['first_name' => 'Jane', 'last_name' => 'Smith']);

    expect($contact->name)->toBe('Made-up Trust (Jane Smith)')
        ->and($contact->isOrganisation())->toBeTrue()
        ->and($contact->access_level)->toBe(AccessLevel::None)
        ->and(Contact::factory()->create(['first_name' => 'Jane', 'last_name' => 'Smith'])->isOrganisation())->toBeFalse();
});

it('bills an organisation-owned lot to its contact', function () {
    // The work-hours case "an organisation lot with two work-hour households and two tenants", from the register.
    foreach (['wh.period_months' => '6', 'wh.period_starts' => '1,7'] as $key => $value) {
        (new PolicySetting(['setting_key' => $key, 'value' => $value, 'effective_from' => '2016-11-19', 'decision_ref' => 'Test']))->save();
    }
    $lot = Lot::factory()->create(['lot_no' => '10', 'street_no' => '30']);
    foreach (['Tenantone', 'Tenanttwo'] as $first) {
        $household = Household::factory()->create(['lot_id' => $lot->id]);
        $tenant = Contact::factory()->create(['first_name' => $first, 'last_name' => 'Madeup', 'birth_date' => '1980-01-01']);
        Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    }
    $org = Contact::factory()->organisation('Made-up Housing Co-op')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id, 'owned_from' => '2010-01-01']);

    $calendar = new PeriodCalendar(app(PolicySettings::class));
    $facts = (new PeriodFactsReader)->read($calendar->containing('2026-08-15'), $calendar);
    $calculator = new ObligationCalculator(FactsBuilder::rules(['ratePerHour' => 25.0, 'orgBilling' => 'shortfall']));
    $lines = $calculator->shortfall($calculator->overview($facts));

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->payer)->toBe('Made-up Housing Co-op (Jane Smith)')
        ->and($lines[0]->hours)->toBe(48.0);
});
