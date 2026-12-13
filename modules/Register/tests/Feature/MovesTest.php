<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\Moves;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
});

it('moves a new person in, lower-casing the email and keeping the address for service', function () {
    $household = Household::factory()->create();

    [$occupancy, $leftFrom, $raised] = app(Moves::class)->moveIn($household, [
        'first_name' => 'Sam', 'last_name' => 'Renter', 'email' => ' Sam@Example.TEST ', 'address_for_service' => 'PO Box 1',
        'role' => 'tenant', 'moved_in' => '2026-01-10', 'managing_agent' => 'Bellingen Realty',
    ], false);

    $contact = Contact::query()->findOrFail($occupancy->contact_id);
    expect($contact->email)->toBe('sam@example.test')
        ->and($contact->address_for_service)->toBe('PO Box 1')
        ->and($occupancy->fresh()->managing_agent)->toBe('Bellingen Realty')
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

it('refuses a managing agent on a family stay', function () {
    $family = Occupancy::factory()->create(['role' => 'family']);

    app(Moves::class)->setManagingAgent($family->id, 'Some Agents');
})->throws(NotFoundHttpException::class);
