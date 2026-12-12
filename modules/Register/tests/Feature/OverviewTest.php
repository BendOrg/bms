<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;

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
    $lot = Lot::factory()->create(['lot_no' => 'L'.$street]);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => $street]);
    $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => $resident]);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant']);
    $ownerPerson = Contact::factory()->create(['first_name' => 'Owner', 'last_name' => $owner ?? 'Landlord'.$street]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $ownerPerson->id]);

    return [$lot, $household, $person];
}

it('lists lots by lot number, in natural order', function () {
    overviewUser(AccessLevel::Secretary);
    overviewLot('10', 'Tenth');
    overviewLot('2', 'Second');
    overviewLot('1', 'First');

    $this->get('/register')->assertOk()->assertSeeInOrder(['First', 'Second', 'Tenth']);
});

it('shows owners, residents per household and the agreement on each row', function () {
    overviewUser(AccessLevel::Treasurer);
    [$lot, $household] = overviewLot('5', 'Resident', 'Landlordson');
    $org = Contact::factory()->organisation('Made-up Housing Co')->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id]);
    $payer = Occupancy::query()->where('household_id', $household->id)->value('contact_id');
    PolicySignature::factory()->create(['household_id' => $household->id, 'contact_id' => $payer]);

    $this->get('/register')->assertOk()
        ->assertSee('Landlordson')->assertSee('Made-up Housing Co')->assertSee('Made-up Resident')
        ->assertSee('10.00')->assertDontSee('no agreement');

    PolicySignature::query()->each(fn ($a) => $a->withdraw('Test'));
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

it('searches by lot number, owner and household label, ignoring case', function (string $q) {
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
    $unconfirmed = Contact::factory()->create(['details_confirmed_at' => null]);
    Occupancy::factory()->create(['contact_id' => $unconfirmed->id, 'household_id' => $household->id, 'role' => 'family']);
    // Looked after by someone: not asked to confirm.
    $child = Contact::factory()->caredForBy($person)->create(['details_confirmed_at' => null]);
    Occupancy::factory()->create(['contact_id' => $child->id, 'household_id' => $household->id, 'role' => 'family']);
    // Moved out: not a resident now.
    $gone = Contact::factory()->create(['details_confirmed_at' => null]);
    Occupancy::factory()->create(['contact_id' => $gone->id, 'household_id' => $household->id, 'moved_out' => '2026-01-01']);
    $done = Occupancy::factory()->create(['moved_out' => '2026-01-01']);
    FinalAccount::query()->create(['occupancy_id' => $done->id, 'raised_on' => '2026-01-02']);

    $tiles = $this->get('/register')->assertOk()->viewData('tiles');

    expect($tiles['empty_households'])->toBe(2)   // the new empty one, and the household of $done
        ->and($tiles['final_accounts'])->toBe(1)
        ->and($tiles['unconfirmed'])->toBe(1)
        ->and($tiles)->not->toHaveKey('corrections');
});

it('links the final accounts tile only for those who may see the list', function () {
    overviewUser(AccessLevel::Secretary);
    overviewLot('1');
    $this->get('/register')->assertDontSee('href="/register/final-accounts"', false);

    overviewUser(AccessLevel::Bookkeeper);
    $this->get('/register')->assertSee('href="/register/final-accounts"', false);
});

it('lets the auditor and the convenor look, with no edit buttons', function (AccessLevel $level) {
    overviewUser($level);
    overviewLot('1', 'Visible');

    $this->get('/register')->assertOk()->assertSee('Visible')->assertDontSee('Add a lot');
})->with([AccessLevel::Auditor, AccessLevel::Convenor]);

it('sends a neighbour to their own lot, or to My details when they have no house', function () {
    $user = overviewUser(AccessLevel::Neighbour);
    $this->get('/register')->assertRedirect('/me');

    [$lot, $household] = overviewLot('8');
    Occupancy::factory()->create(['contact_id' => $user->id, 'household_id' => $household->id, 'role' => 'tenant']);

    $this->get('/register')->assertRedirect("/register/lots/{$lot->id}");
});

it('keeps the search for those who see the roll', function () {
    overviewUser(AccessLevel::Neighbour);
    $this->get('/register/search?q=a')->assertForbidden();
});

it('has no house-number column, since each household carries its own label', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
    overviewLot('77');

    $this->get('/register')->assertOk()->assertDontSee('<th>House</th>', false)->assertSee('<th>Lot</th><th>Unit ent.</th>', false);
});

it('counts a household as signed only when every policy for invoice recipients is signed, as the lot page does', function () {
    overviewUser(AccessLevel::Treasurer);
    [$lot, $household] = overviewLot('6');
    $payer = Occupancy::query()->where('household_id', $household->id)->value('contact_id');
    PolicySignature::factory()->create(['household_id' => $household->id, 'contact_id' => $payer]);

    $water = Modules\Core\Models\Policy::create([
        'key' => 'doc-water-agreement', 'kind' => Modules\Core\Models\Policy::DOCUMENT, 'title' => 'Made-up Water Agreement',
        'description' => '', 'signed_by' => 'invoice_recipients', 'module' => null,
    ]);
    $waterVersion = Modules\Register\Register\PolicySignatures::takenOverVersion($water, 1, '2020-01-01', 'Version 1');

    $this->get("/register/lots/{$lot->id}")->assertOk()->assertSee('no Made-up Water Agreement signed by');
    $this->get('/register')->assertOk()->assertSee('no agreement');

    PolicySignature::factory()->create(['household_id' => $household->id, 'contact_id' => $payer, 'policy_version_id' => $waterVersion->id]);
    $this->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('no Made-up Water Agreement');
    $this->get('/register')->assertOk()->assertDontSee('no agreement');
});
