<?php

use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Signatures\PolicySignatures;

/** A household whose first resident (and so its bill recipient) is the returned contact. */
function agrPayerHousehold(string $first = 'Paula', string $last = 'Payer'): array
{
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id, 'label' => '7a']);
    $payer = Contact::factory()->create(['first_name' => $first, 'last_name' => $last]);
    Occupancy::factory()->create(['contact_id' => $payer->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    return [$household, $payer];
}

function agrAgreementEditor(): void
{
    test()->actingAs(Contact::factory()->inGroup('admin-team')->create());
}

it('records the agreement as signed by the resident who receives the household bills', function () {
    agrAgreementEditor();
    [$household, $payer] = agrPayerHousehold();

    $version = PolicySignatures::firstElectricityVersion('2020-01-01');
    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => $version->id, 'signed_on' => '2024-03-03'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'The Electricity Agreement v1 is recorded for 7a, signed by Paula Payer.');

    expect(PolicySignature::sole()->contact_id)->toBe($payer->id);
});

it('refuses an agreement for a household where nobody receives the bills', function () {
    agrAgreementEditor();
    $household = Household::factory()->create();

    $version = PolicySignatures::firstElectricityVersion('2020-01-01');
    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => $version->id, 'signed_on' => '2024-03-03'])
        ->assertSessionHasErrors(['policy_version_id' => 'Nobody living here receives the household bills, so nobody can sign yet.']);

    expect(PolicySignature::count())->toBe(0);
});

it('shows who signed, and asks for a new agreement once the bills go to someone else', function () {
    agrAgreementEditor();
    [$household, $payer] = agrPayerHousehold();
    PolicySignature::factory()->create(['household_id' => $household->id, 'contact_id' => $payer->id, 'signed_on' => '2024-03-03']);

    $this->followingRedirects()->get("/register/lots/{$household->lot_id}")
        ->assertSeeTextInOrder(['Electricity Agreement', 'v1 signed', 'by Paula Payer, 3 Mar 2024']);

    $next = Contact::factory()->create(['first_name' => 'Nico', 'last_name' => 'Next']);
    $home = Occupancy::factory()->create(['contact_id' => $next->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2021-01-01']);
    Occupancy::moveBillsTickTo($home);

    $this->followingRedirects()->get("/register/lots/{$household->lot_id}")
        ->assertSeeTextInOrder(['Electricity Agreement', 'not signed', 'Nico Next receives the bills'])
        ->assertSeeText('v1, signed by Paula Payer 3 Mar 2024');
    $this->get('/register')->assertSee('no agreement');
});

it('says when nobody receives the bills', function () {
    agrAgreementEditor();
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    PolicySignatures::electricityAgreement();

    $this->followingRedirects()->get("/register/lots/{$household->lot_id}")
        ->assertSeeTextInOrder(['Electricity Agreement', 'not signed', 'Nobody receives the bills']);
});
