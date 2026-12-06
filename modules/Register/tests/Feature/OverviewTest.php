<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Organisation;
use Modules\Register\Models\Person;

uses(RefreshDatabase::class);

function overviewUser(AccessLevel $level): Contact
{
    $user = Contact::factory()->level($level)->create();
    test()->actingAs($user);

    return $user;
}

/** A lot with one household, one owner and one resident, all made up. */
function overviewLot(string $street, string $resident = 'Resident', ?string $owner = null): array
{
    $lot = Lot::factory()->create(['lot_no' => 'L'.$street, 'street_no' => $street]);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => $street]);
    $person = Person::factory()->create(['first_name' => 'Made-up', 'last_name' => $resident]);
    Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant']);
    $ownerPerson = Person::factory()->create(['first_name' => 'Owner', 'last_name' => $owner ?? 'Landlord'.$street]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'person_id' => $ownerPerson->id]);

    return [$lot, $household, $person];
}

it('lists lots by house number, numerically', function () {
    overviewUser(AccessLevel::Secretary);
    overviewLot('10', 'Tenth');
    overviewLot('2', 'Second');
    overviewLot('1', 'First');

    $this->get('/register')->assertOk()->assertSeeInOrder(['First', 'Second', 'Tenth']);
});

it('shows owners, residents per household and the agreement on each row', function () {
    overviewUser(AccessLevel::Treasurer);
    [$lot, $household] = overviewLot('5', 'Resident', 'Landlordson');
    $org = Organisation::factory()->create(['name' => 'Made-up Housing Co']);
    LotOwner::factory()->forOrganisation($org)->create(['lot_id' => $lot->id]);
    ElectricityAgreement::factory()->create(['household_id' => $household->id]);

    $this->get('/register')->assertOk()
        ->assertSee('Landlordson')->assertSee('Made-up Housing Co')->assertSee('Made-up Resident')
        ->assertSee('10.00')->assertDontSee('no agreement');

    ElectricityAgreement::query()->each(fn ($a) => $a->withdraw('Test'));
    $this->get('/register')->assertSee('no agreement');
});

it('does not list people who moved out or owners who sold', function () {
    overviewUser(AccessLevel::Secretary);
    [$lot, $household, $person] = overviewLot('7', 'Leaver', 'Seller');
    Occupancy::query()->update(['moved_out' => '2026-01-01']);
    LotOwner::query()->update(['owned_to' => '2026-01-01']);

    $this->get('/register')->assertOk()->assertDontSee('Leaver')->assertDontSee('Seller');
});

it('searches by resident last name and returns only that lot', function () {
    overviewUser(AccessLevel::Secretary);
    overviewLot('3', 'Findable');
    overviewLot('4', 'Other');

    $this->get('/register/search?q=findable')->assertOk()
        ->assertSee('Findable')->assertDontSee('Other')
        ->assertDontSee('<html', false);
});

it('searches by lot number, house number, owner and household label, ignoring case', function (string $q) {
    overviewUser(AccessLevel::Secretary);
    [$lot, $household] = overviewLot('12', 'Wanted', 'Zebra');
    $household->update(['label' => '12 Back']);
    overviewLot('13', 'Unwanted', 'Aardvark');

    $html = $this->get('/register/search?q='.urlencode($q))->assertOk()->getContent();
    expect($html)->toContain('Wanted')->and($html)->not->toContain('Aardvark');
})->with(['L12', '12', 'zebra', '12 BACK']);

it('searches from the plain form too, with the page around it', function () {
    overviewUser(AccessLevel::Secretary);
    overviewLot('3', 'Findable');
    overviewLot('4', 'Other');

    $this->get('/register?q=findable')->assertOk()->assertSee('Findable')->assertDontSee('Made-up Other');
});

it('counts the tiles', function () {
    overviewUser(AccessLevel::Treasurer);
    [$lot, $household, $person] = overviewLot('1');
    $empty = Household::factory()->create(['lot_id' => $lot->id, 'label' => '1b']);
    Person::query()->update(['details_confirmed_at' => now()]);
    $unconfirmed = Person::factory()->create();
    Occupancy::factory()->create(['person_id' => $unconfirmed->id, 'household_id' => $household->id, 'role' => 'family']);
    // Looked after by someone: not asked to confirm.
    $child = Person::factory()->create(['carer_person_id' => $person->id]);
    Occupancy::factory()->create(['person_id' => $child->id, 'household_id' => $household->id, 'role' => 'family']);
    // Moved out: not a resident now.
    $gone = Person::factory()->create();
    Occupancy::factory()->create(['person_id' => $gone->id, 'household_id' => $household->id, 'moved_out' => '2026-01-01']);
    $done = Occupancy::factory()->create(['moved_out' => '2026-01-01']);
    FinalAccount::query()->create(['occupancy_id' => $done->id, 'raised_on' => '2026-01-02']);

    $tiles = $this->get('/register')->assertOk()->viewData('tiles');

    expect($tiles['empty_households'])->toBe(2)   // the new empty one, and the household of $done
        ->and($tiles['final_accounts'])->toBe(1)
        ->and($tiles['unconfirmed'])->toBe(1)
        ->and($tiles['corrections'])->toBe(0);
});

it('links the final accounts tile only for those who may see the list', function () {
    overviewUser(AccessLevel::Secretary);
    overviewLot('1');
    $this->get('/register')->assertDontSee('href="/register/final-accounts"', false)
        ->assertSee('href="/register/corrections"', false);

    overviewUser(AccessLevel::Bookkeeper);
    $this->get('/register')->assertSee('href="/register/final-accounts"', false)
        ->assertDontSee('href="/register/corrections"', false);
});

it('lets the auditor and the convenor look, with no edit buttons', function (AccessLevel $level) {
    overviewUser($level);
    overviewLot('1', 'Visible');

    $this->get('/register')->assertOk()->assertSee('Visible')->assertDontSee('Add a lot');
})->with([AccessLevel::Auditor, AccessLevel::Convenor]);

it('sends a neighbour to their own lot, to My details when they have no house, or home when they have no person', function () {
    $user = overviewUser(AccessLevel::Neighbour);
    $this->get('/register')->assertRedirect('/');

    $own = Person::factory()->create(['user_id' => $user->id, 'details_confirmed_at' => now()]);
    $user->unsetRelation('person');
    $this->get('/register')->assertRedirect('/me');
    $own->user_id = null;
    $own->save();
    $user->unsetRelation('person');

    [$lot, $household, $person] = overviewLot('8');
    $person->user_id = $user->id;
    $person->details_confirmed_at = now();
    $person->save();
    $user->unsetRelation('person');

    $this->get('/register')->assertRedirect("/register/lots/{$lot->id}");
});

it('keeps the search for those who see the roll', function () {
    overviewUser(AccessLevel::Neighbour);
    $this->get('/register/search?q=a')->assertForbidden();
});
