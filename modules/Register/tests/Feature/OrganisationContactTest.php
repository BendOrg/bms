<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Mail\Invitation;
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

it('never saves an organisation contact with a log-in level', function () {
    $org = Contact::factory()->organisation()->create();
    $org->access_level = AccessLevel::Neighbour;

    expect(fn () => $org->save())->toThrow(InvalidArgumentException::class, 'An organisation contact cannot have a log-in.')
        ->and($org->fresh()->access_level)->toBe(AccessLevel::None)
        ->and(fn () => Contact::factory()->organisation()->level(AccessLevel::Treasurer)->create())->toThrow(InvalidArgumentException::class);
});

it('refuses to invite an organisation contact, leaving it without a log-in', function () {
    Mail::fake();
    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();
    $org = Contact::factory()->organisation()->create(['email' => 'trust@example.test']);

    $this->actingAs($secretary)->get("/contacts/{$org->id}")->assertOk()->assertDontSee('Give a log-in');
    $this->patch("/contacts/{$org->id}/level", ['access_level' => 'neighbour'])->assertSessionHasErrors(['access_level' => 'An organisation contact cannot have a log-in.']);

    expect(fn () => app(InviteUser::class)->giveLogin($org->fresh(), AccessLevel::Neighbour, $secretary))
        ->toThrow(InvalidArgumentException::class);
    $org->refresh();
    expect($org->access_level)->toBe(AccessLevel::None)->and($org->password)->toBeNull()->and($org->invited_at)->toBeNull();
    Mail::assertNothingSent();
    Mail::assertNotSent(Invitation::class);
});

it('refuses giving an organisation contact a level on its page', function () {
    $admin = Contact::factory()->level(AccessLevel::Secretary)->create();
    $org = Contact::factory()->organisation()->create();

    $this->actingAs($admin)->patch("/contacts/{$org->id}/level", ['access_level' => 'neighbour'])
        ->assertSessionHasErrors(['access_level' => 'An organisation contact cannot have a log-in.']);
    expect($org->fresh()->access_level)->toBe(AccessLevel::None);
});

it('leaves organisations out of the move-in list and refuses to move one in', function () {
    (new PolicySetting(['setting_key' => 'wh.roles_owing', 'value' => 'owner,tenant,family', 'effective_from' => '2026-01-01', 'decision_ref' => 'Test']))->save();
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
    $household = Household::factory()->create();
    $organisation = Contact::factory()->organisation('Made-up Bench Trust')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);

    $this->get("/register/households/{$household->id}/move-in")->assertOk()->assertDontSee('Smith, Jane');

    $this->post("/register/households/{$household->id}/move-in", ['contact_id' => $organisation->id, 'role' => 'owner', 'moved_in' => '2026-02-01'])
        ->assertSessionHasErrors(['contact_id' => 'An organisation cannot live on a lot. Choose a person, such as the one we write to for it.']);
    expect(Occupancy::query()->count())->toBe(0);
});
