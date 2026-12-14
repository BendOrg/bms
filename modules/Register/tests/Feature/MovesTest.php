<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\Moves;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
});

/** The agency of that name, made once and linked to an ownership elsewhere, so it is on the list. */
function mvAgency(string $name, ?string $address = null): Contact
{
    $found = Contact::query()->where('organisation_name', $name)->first();
    if ($found !== null) {
        return $found;
    }
    $agency = Contact::factory()->organisation($name)->create(['first_name' => '', 'last_name' => '', 'address_for_service' => $address]);
    LotOwner::factory()->create(['agent_contact_id' => $agency->id]);

    return $agency;
}

it('moves a new person in, lower-casing the email and keeping the address for service', function () {
    $household = Household::factory()->create();

    [$occupancy, $leftFrom, $raised] = app(Moves::class)->moveIn($household, [
        'first_name' => 'Sam', 'last_name' => 'Renter', 'email' => ' Sam@Example.TEST ', 'address_for_service' => 'PO Box 1',
        'role' => 'tenant', 'moved_in' => '2026-01-10', 'household_agency' => (string) mvAgency('Bellingen Realty')->id,
    ], false);

    $contact = Contact::query()->findOrFail($occupancy->contact_id);
    expect($contact->email)->toBe('sam@example.test')
        ->and($contact->address_for_service)->toBe('PO Box 1')
        ->and($household->fresh()->agentOn('2026-01-10')->agency->organisation_name)->toBe('Bellingen Realty')
        ->and($leftFrom)->toBeEmpty()
        ->and($raised)->toBeFalse();
});

it('refuses to move someone in who lives elsewhere without the say-so', function () {
    $person = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'owner', 'moved_in' => '2020-01-01', 'moved_out' => null]);
    $household = Household::factory()->create();

    app(Moves::class)->moveIn($household, ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2026-01-10'], false);
})->throws(ValidationException::class);

it('reports lives_elsewhere as the error key', function () {
    $person = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'owner', 'moved_in' => '2020-01-01', 'moved_out' => null]);
    $household = Household::factory()->create();

    try {
        app(Moves::class)->moveIn($household, ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2026-01-10'], false);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('lives_elsewhere');
    }
});

it('moves a tenant out and raises a final account', function () {
    $stay = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => null]);

    [$occupancy, $raised] = app(Moves::class)->moveOut($stay->id, '2026-01-05', 'Gone');

    expect($raised)->toBeTrue()
        ->and($occupancy->id)->toBe($stay->id)
        ->and(FinalAccount::query()->where('occupancy_id', $stay->id)->exists())->toBeTrue();
});

it('withdraws a stay with its open final account', function () {
    $stay = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => null]);
    app(Moves::class)->moveOut($stay->id, '2026-01-05', null);

    $withdrawn = app(Moves::class)->withdrawStay($stay->id, 'Entered by mistake');

    $final = FinalAccount::query()->where('occupancy_id', $stay->id)->firstOrFail();
    expect($withdrawn->withdrawn_at)->not->toBeNull()
        ->and($withdrawn->fresh()->withdrawal_reason)->toBe('Entered by mistake')
        ->and($final->withdrawn_at)->not->toBeNull()
        ->and($final->withdrawal_reason)->toBe('Entered by mistake');
});
