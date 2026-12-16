<?php

use Modules\Core\Models\Contact;
use Modules\Core\Privacy\ContactReference;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;

/** A household of two: the first to move in receives its bills. Returns [ticked, other]. */
function farHousehold(): array
{
    $household = Household::factory()->create(['label' => 'House of Made-ups']);
    $ticked = Occupancy::factory()->create([
        'contact_id' => Contact::factory()->create(['first_name' => 'Tia', 'last_name' => 'Ticked'])->id,
        'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01',
    ]);
    $other = Occupancy::factory()->create([
        'contact_id' => Contact::factory()->create(['first_name' => 'Oren', 'last_name' => 'Other'])->id,
        'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2021-01-01',
    ]);

    return [$ticked->fresh(), $other->fresh()];
}

it('stamps the leaver as recipient when they received the bills, though the tick passes on (#191)', function () {
    [$ticked, $other] = farHousehold();
    expect($ticked->receives_bills)->toBeTrue();

    $ticked->endOn('2026-10-31', '2026-11-01');

    $account = FinalAccount::query()->sole();
    expect($account->recipient_contact_id)->toBe($ticked->contact_id)
        ->and($other->fresh()->receives_bills)->toBeTrue()
        ->and($ticked->fresh()->receives_bills)->toBeFalse();
});

it('stamps the housemate who receives the bills when someone else moves out (#191)', function () {
    [$ticked, $other] = farHousehold();

    $other->endOn('2026-10-31', '2026-11-01');

    expect(FinalAccount::query()->sole()->recipient_contact_id)->toBe($ticked->contact_id);
});

it('shows the stamped recipient on the final accounts page, not today\'s tick (#191)', function () {
    [$ticked, $other] = farHousehold();
    $other->endOn('2026-10-31', '2026-11-01');
    // The bills move to someone else after the account was raised.
    $newcomer = Occupancy::factory()->create([
        'contact_id' => Contact::factory()->create(['first_name' => 'Nell', 'last_name' => 'Newcomer'])->id,
        'household_id' => $ticked->household_id, 'role' => 'tenant', 'moved_in' => '2026-11-02',
    ]);
    Occupancy::moveBillsTickTo($newcomer);

    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create())->get('/register/final-accounts')->assertOk()
        ->assertSee('Tia Ticked')
        ->assertDontSee('Nell Newcomer');
});

it('keeps the recipient unchanged once stamped (#191)', function () {
    [, $other] = farHousehold();
    $other->endOn('2026-10-31', '2026-11-01');
    $account = FinalAccount::query()->sole();

    $account->recipient_contact_id = $other->contact_id;
    expect(fn () => $account->save())->toThrow(LogicException::class);
});

it('declares the recipient kept, and knows a stamped recipient had bills after the tick moved on (#191)', function () {
    $kept = collect(app(PersonalDataRegistry::class)->references())->first(fn ($r) => $r->key() === 'final_accounts.recipient_contact_id');
    expect($kept?->kind)->toBe(ContactReference::KEPT);

    [$ticked] = farHousehold();
    $ticked->endOn('2026-10-31', '2026-11-01');

    expect($ticked->fresh()->receives_bills)->toBeFalse()
        ->and(app(PersonalDataRegistry::class)->hadBills($ticked->contact))->toBeTrue();
});
