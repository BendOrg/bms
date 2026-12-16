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

/** The error keys and messages a move-in throws, or [] when it goes through. */
function mvErrors(Household $household, array $data, bool $confirmed = false): array
{
    try {
        app(Moves::class)->moveIn($household, $data, $confirmed);

        return [];
    } catch (ValidationException $e) {
        return $e->errors();
    }
}

it('refuses a back-dated home that overlaps an ended home elsewhere (#185)', function () {
    $person = Contact::factory()->create(['first_name' => 'Pat', 'last_name' => 'Mover']);
    $earlier = Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2023-01-01']);
    $household = Household::factory()->create();

    expect(mvErrors($household, ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2022-06-01'], true))
        ->toHaveKey('contact_id');
    expect(mvErrors($household, ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2023-01-01']))->toBe([]);
    expect(Occupancy::query()->where('contact_id', $person->id)->count())->toBe(2)
        ->and($earlier->fresh()->moved_out->toDateString())->toBe('2023-01-01');
});

it('refuses a back-dated home that overlaps a later ended home elsewhere (#185)', function () {
    $person = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2024-01-01', 'moved_out' => '2025-01-01']);

    expect(mvErrors(Household::factory()->create(), ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2019-01-01']))
        ->toHaveKey('contact_id');
});

it('lets a stay overlap a home elsewhere, but nothing overlap within the same household (#185)', function () {
    $person = Contact::factory()->create();
    $household = Household::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2023-01-01']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'visitor', 'moved_in' => '2024-01-01', 'expected_until' => '2024-02-01', 'moved_out' => '2024-02-01']);

    // A visit elsewhere during the home is fine.
    expect(mvErrors(Household::factory()->create(), ['contact_id' => $person->id, 'role' => 'visitor', 'moved_in' => '2021-01-01', 'expected_until' => '2021-02-01']))->toBe([]);
    // In the household of the earlier visit, a home from before its end overlaps it.
    expect(mvErrors($household, ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2023-06-01']))->toHaveKey('contact_id');
    expect(mvErrors($household, ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2024-02-01']))->toBe([]);
});

it('ignores withdrawn stays when checking overlaps (#185)', function () {
    $person = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2023-01-01'])
        ->withdraw('Entered by mistake');

    expect(mvErrors(Household::factory()->create(), ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2021-01-01']))->toBe([]);
});
