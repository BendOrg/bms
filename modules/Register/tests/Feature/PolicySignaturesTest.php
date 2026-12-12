<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Register\PolicySignatures;

uses(RefreshDatabase::class);

function signedPolicy(string $signedBy): Policy
{
    return Policy::create(['key' => 'doc-'.$signedBy, 'kind' => Policy::DOCUMENT, 'title' => 'Test '.$signedBy, 'description' => '', 'signed_by' => $signedBy]);
}

function signHousehold(string $label): array
{
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id, 'label' => $label]);
    $payer = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $payer->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    return [$household, $payer];
}

it('creates the Electricity Agreement policy for invoice recipients', function () {
    $policy = PolicySignatures::electricityAgreement();

    expect($policy->key)->toBe('doc-electricity-agreement')
        ->and($policy->title)->toBe('Electricity Agreement')
        ->and($policy->signed_by)->toBe('invoice_recipients')
        ->and($policy->kind)->toBe(Policy::DOCUMENT)->and($policy->module)->toBeNull()
        ->and(Policy::where('key', 'doc-electricity-agreement')->count())->toBe(1);
});

it('is owed by each household\'s bill recipient, once per household', function () {
    [$a, $payerA] = signHousehold('1a');
    [$b, $payerB] = signHousehold('1b');
    Occupancy::factory()->create(['household_id' => $a->id, 'role' => 'family', 'moved_in' => '2020-01-01']);

    $owed = PolicySignatures::owed(signedPolicy('invoice_recipients'), '2026-12-12');

    expect($owed->all())->toEqualCanonicalizing([
        ['contact_id' => $payerA->id, 'household_id' => $a->id],
        ['contact_id' => $payerB->id, 'household_id' => $b->id],
    ]);
});

it('is owed by someone who receives the bills of two households, for each', function () {
    [$a, $payer] = signHousehold('2a');
    $b = Household::factory()->create(['lot_id' => $a->lot_id, 'label' => '2b']);
    Occupancy::factory()->create(['contact_id' => $payer->id, 'household_id' => $b->id, 'role' => 'owner', 'moved_in' => '2020-01-01']);

    expect(PolicySignatures::owed(signedPolicy('invoice_recipients'), '2026-12-12'))->toHaveCount(2);
});

it('is owed by every resident and every carer when it is for everyone', function () {
    [, $resident] = signHousehold('3a');
    $carer = Contact::factory()->create();
    CarerLink::factory()->create(['contact_id' => $resident->id, 'carer_contact_id' => $carer->id, 'from' => '2020-01-01']);
    $gone = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $gone->id, 'moved_in' => '2019-01-01', 'moved_out' => '2020-01-01']);

    $owed = PolicySignatures::owed(signedPolicy('everyone'), '2026-12-12');

    expect($owed->pluck('contact_id')->all())->toEqualCanonicalizing([$resident->id, $carer->id])
        ->and($owed->pluck('household_id')->filter()->all())->toBe([]);
});

it('is owed by nobody when it is for nobody', function () {
    signHousehold('4a');

    expect(PolicySignatures::owed(signedPolicy('nobody'), '2026-12-12'))->toHaveCount(0);
});

it('counts a signature of the old version until the new one takes effect', function () {
    [$household, $payer] = signHousehold('5a');
    $policy = PolicySignatures::electricityAgreement();
    $v1 = PolicySignatures::takenOverVersion($policy, 1, '2020-01-01', 'v1');
    PolicySignatures::takenOverVersion($policy, 2, '2030-01-01', 'v2');
    PolicySignature::factory()->create(['policy_version_id' => $v1->id, 'contact_id' => $payer->id, 'household_id' => $household->id]);

    expect(PolicySignatures::isSigned($policy, $payer->id, $household->id, '2029-12-31'))->toBeTrue()
        ->and(PolicySignatures::isSigned($policy, $payer->id, $household->id, '2030-01-01'))->toBeFalse()
        ->and(PolicySignatures::isSigned($policy, $payer->id, null, '2029-12-31'))->toBeFalse();
});

it('does not count a withdrawn signature, or one before any version is in force', function () {
    [$household, $payer] = signHousehold('6a');
    $policy = PolicySignatures::electricityAgreement();
    $v1 = PolicySignatures::takenOverVersion($policy, 1, '2020-01-01', 'v1');
    $signature = PolicySignature::factory()->create(['policy_version_id' => $v1->id, 'contact_id' => $payer->id, 'household_id' => $household->id]);

    expect(PolicySignatures::isSigned($policy, $payer->id, $household->id, '2019-12-31'))->toBeFalse()
        ->and(PolicySignatures::isSigned($policy, $payer->id, $household->id, '2026-12-12'))->toBeTrue();

    $signature->withdraw('Wrong household');
    expect(PolicySignatures::isSigned($policy, $payer->id, $household->id, '2026-12-12'))->toBeFalse();
});

it('makes the household unsigned when the bills go to someone else', function () {
    [$household, $payer] = signHousehold('7a');
    $version = PolicySignatures::firstElectricityVersion('2020-01-01');
    PolicySignature::factory()->create(['policy_version_id' => $version->id, 'contact_id' => $payer->id, 'household_id' => $household->id]);
    expect($household->agreementInForce('2026-12-12'))->not->toBeNull();

    $next = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2021-01-01']);
    Occupancy::moveBillsTickTo($next);

    expect($household->agreementInForce('2026-12-12'))->toBeNull()
        ->and(PolicySignatures::owed(PolicySignatures::electricityAgreement(), '2026-12-12')->pluck('contact_id')->all())->toBe([$next->contact_id]);
});

it('writes an audit entry when a signature is recorded and withdrawn, and needs a reason to withdraw', function () {
    $user = Contact::factory()->level(AccessLevel::Secretary)->create();
    $this->actingAs($user);
    [$household, $payer] = signHousehold('8a');
    $version = PolicySignatures::firstElectricityVersion('2020-01-01');

    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => $version->id, 'signed_on' => '2026-01-05'])
        ->assertSessionHasNoErrors();
    $signature = PolicySignature::sole();
    expect(AuditEntry::where('subject_type', PolicySignature::class)->where('action', 'create')->count())->toBe(1)
        ->and($signature->recorded_by)->toBe($user->id);

    $this->post("/register/signatures/{$signature->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    expect($signature->fresh()->withdrawn_at)->toBeNull();

    $this->post("/register/signatures/{$signature->id}/withdraw", ['reason' => 'Signed the wrong version'])->assertSessionHasNoErrors();
    expect($signature->fresh()->withdrawal_reason)->toBe('Signed the wrong version')
        ->and(AuditEntry::where('subject_type', PolicySignature::class)->where('action', 'withdraw')->count())->toBe(1);
});

it('refuses a second signature of the same version for the same household, and a version not accepted', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
    [$household] = signHousehold('9a');
    $version = PolicySignatures::firstElectricityVersion('2020-01-01');

    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => $version->id, 'signed_on' => '2026-01-05'])->assertSessionHasNoErrors();
    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => $version->id, 'signed_on' => '2026-01-06'])->assertSessionHasErrors('policy_version_id');
    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => 999999, 'signed_on' => '2026-01-06'])->assertSessionHasErrors('policy_version_id');

    expect(PolicySignature::count())->toBe(1);
});

it('never edits or deletes a signature', function () {
    $signature = PolicySignature::factory()->create();

    expect(fn () => $signature->delete())->toThrow(LogicException::class);
    $signature->signed_on = '2021-01-01';
    expect(fn () => $signature->save())->toThrow(LogicException::class);
});

it('shows the record-a-signature form only to those who may record signatures', function () {
    [$household] = signHousehold('10a');
    PolicySignatures::firstElectricityVersion('2020-01-01');

    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
    $this->get("/register/lots/{$household->lot_id}")->assertOk()->assertSee('Record a signature')->assertSee('Electricity Agreement v1, in effect from 1 Jan 2020');

    $this->actingAs(Contact::factory()->level(AccessLevel::Bookkeeper)->create());
    $this->get("/register/lots/{$household->lot_id}")->assertOk()->assertDontSee('Record a signature');
});

it('refuses a signing date after today', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
    [$household] = signHousehold('10a');
    $version = PolicySignatures::firstElectricityVersion('2020-01-01');

    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => $version->id, 'signed_on' => '2026-12-13'])
        ->assertSessionHasErrors(['signed_on' => 'The signing date cannot be after today (2026-12-12).']);
    expect(PolicySignature::count())->toBe(0);

    $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => $version->id, 'signed_on' => '2026-12-12'])
        ->assertSessionHasNoErrors();
    expect(PolicySignature::count())->toBe(1);
});
