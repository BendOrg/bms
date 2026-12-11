<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;

uses(RefreshDatabase::class);

/** A household whose first resident (and so its bill recipient) is the returned contact. */
function payerHousehold(string $first = 'Paula', string $last = 'Payer'): array
{
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id, 'label' => '7a']);
    $payer = Contact::factory()->create(['first_name' => $first, 'last_name' => $last]);
    Occupancy::factory()->create(['contact_id' => $payer->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    return [$household, $payer];
}

function agreementEditor(): void
{
    test()->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
}

it('records the agreement as signed by the resident who receives the household bills', function () {
    agreementEditor();
    [$household, $payer] = payerHousehold();

    $this->post("/register/households/{$household->id}/agreements", ['version' => '2024.1', 'signed_on' => '2024-03-03'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Electricity Agreement v2024.1 is recorded for 7a, signed by Paula Payer.');

    expect(ElectricityAgreement::sole()->contact_id)->toBe($payer->id);
});

it('refuses an agreement for a household where nobody receives the bills', function () {
    agreementEditor();
    $household = Household::factory()->create();

    $this->post("/register/households/{$household->id}/agreements", ['version' => '2024.1', 'signed_on' => '2024-03-03'])
        ->assertSessionHasErrors(['version' => 'Nobody living here receives the household bills, so nobody can sign the Electricity Agreement yet.']);

    expect(ElectricityAgreement::count())->toBe(0);
});

it('shows who signed, and asks for a new agreement once the bills go to someone else', function () {
    agreementEditor();
    [$household, $payer] = payerHousehold();
    ElectricityAgreement::factory()->create(['household_id' => $household->id, 'contact_id' => $payer->id, 'version' => '2024.1', 'signed_on' => '2024-03-03']);

    $this->get("/register/lots/{$household->lot_id}")
        ->assertSee('Electricity Agreement v2024.1, signed by Paula Payer 3 Mar 2024');

    $next = Contact::factory()->create(['first_name' => 'Nico', 'last_name' => 'Next']);
    $home = Occupancy::factory()->create(['contact_id' => $next->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2021-01-01']);
    Occupancy::moveBillsTickTo($home);

    $this->get("/register/lots/{$household->lot_id}")
        ->assertSee('no Electricity Agreement signed by Nico Next')
        ->assertSeeText('v2024.1, signed by Paula Payer 3 Mar 2024');
    $this->get('/register')->assertSee('no agreement');
});

it('says when nobody receives the bills, and names no signer for an agreement from before signers were kept', function () {
    agreementEditor();
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    ElectricityAgreement::factory()->create(['household_id' => $household->id, 'contact_id' => null, 'version' => '1.0', 'signed_on' => '2023-02-01']);

    $this->get("/register/lots/{$household->lot_id}")
        ->assertSee('no Electricity Agreement: nobody receives the bills')
        ->assertSeeText('v1.0, signer not recorded, 1 Feb 2023');
});
