<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Modules\Register\Models\CurrencyChoice;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;

uses(RefreshDatabase::class);

function currencyEditor(AccessLevel $level = AccessLevel::Treasurer): Contact
{
    $user = Contact::factory()->level($level)->create();
    test()->actingAs($user);

    return $user;
}

function altCurrencyNamed(string $name = 'Sapphs'): void
{
    (new PolicySetting(['setting_key' => 'wh.alt_currency_name', 'value' => $name, 'effective_from' => '2016-01-01', 'decision_ref' => 'Test decision']))->save();
}

function currencyOwner(): LotOwner
{
    return LotOwner::factory()->create([
        'lot_id' => Lot::factory()->create()->id, 'owned_from' => '2020-01-01',
        'contact_id' => Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Owner'])->id,
    ]);
}

it('records a dated choice of currency for an owner, audited', function () {
    currencyEditor();
    altCurrencyNamed();
    $owner = currencyOwner();

    $this->post("/register/lot-owners/{$owner->id}/currency", ['currency' => 'alternative', 'effective_from' => '2027-01-01'])
        ->assertRedirect("/register/lots/{$owner->lot_id}")->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Made-up Owner pays work hours in Sapphs from 1 Jan 2027.');

    $choice = CurrencyChoice::query()->sole();
    expect($choice->lot_owner_id)->toBe($owner->id)->and($choice->currency)->toBe('alternative')
        ->and($choice->effective_from->toDateString())->toBe('2027-01-01')
        ->and(AuditEntry::where('action', 'create')->where('subject_type', $choice->getMorphClass())->count())->toBe(1);
});

it('finds the choice in force on a day, the latest one starting on or before it', function () {
    $owner = currencyOwner();
    CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'currency' => 'dollars', 'effective_from' => '2026-01-01']);
    CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'currency' => 'alternative', 'effective_from' => '2026-07-01']);
    $withdrawn = CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'currency' => 'dollars', 'effective_from' => '2026-10-01']);
    $withdrawn->withdraw('Typed the wrong date');

    expect(CurrencyChoice::inForce($owner->id, '2025-12-31'))->toBeNull()
        ->and(CurrencyChoice::inForce($owner->id, '2026-06-30')->currency)->toBe('dollars')
        ->and(CurrencyChoice::inForce($owner->id, '2026-07-01')->currency)->toBe('alternative')
        ->and(CurrencyChoice::inForce($owner->id, '2026-12-31')->currency)->toBe('alternative');
});

it('refuses an unknown currency, a date before the ownership, a second choice on the same date, or a former owner', function () {
    currencyEditor();
    altCurrencyNamed();
    $owner = currencyOwner();
    CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'effective_from' => '2027-01-01']);

    $this->post("/register/lot-owners/{$owner->id}/currency", ['currency' => 'bitcoin', 'effective_from' => '2027-02-01'])->assertSessionHasErrors('currency');
    $this->post("/register/lot-owners/{$owner->id}/currency", ['currency' => 'dollars', 'effective_from' => '2019-12-31'])->assertSessionHasErrors('effective_from');
    $this->post("/register/lot-owners/{$owner->id}/currency", ['currency' => 'dollars', 'effective_from' => '2027-01-01'])->assertSessionHasErrors('effective_from');

    expect(CurrencyChoice::query()->count())->toBe(1);
});

it('lets only the owner who receives the invoices choose the currency', function () {
    currencyEditor();
    altCurrencyNamed();
    $payer = currencyOwner();
    $coOwner = LotOwner::factory()->create(['lot_id' => $payer->lot_id, 'owned_from' => '2021-01-01']);
    $former = LotOwner::factory()->create(['lot_id' => $payer->lot_id, 'owned_from' => '2010-01-01', 'owned_to' => '2020-01-01']);

    foreach ([$coOwner, $former] as $other) {
        $this->post("/register/lot-owners/{$other->id}/currency", ['currency' => 'dollars', 'effective_from' => '2025-01-01'])
            ->assertSessionHasErrors(['currency' => 'Only the owner who receives the invoices chooses the work hours currency.']);
    }

    expect($coOwner->fresh()->receives_invoice)->toBeFalse()
        ->and(CurrencyChoice::query()->count())->toBe(0);
    $this->get("/register/lots/{$payer->lot_id}")->assertOk()
        ->assertSee("/register/lot-owners/{$payer->id}/currency", false)
        ->assertDontSee("/register/lot-owners/{$coOwner->id}/currency", false)
        ->assertDontSee("/register/lot-owners/{$former->id}/currency", false);
});

it('shows the currency history of an owner who no longer receives the invoices, with its withdraw control', function () {
    currencyEditor();
    altCurrencyNamed();
    $first = currencyOwner();
    $second = LotOwner::factory()->create(['lot_id' => $first->lot_id, 'owned_from' => '2021-01-01']);
    $choice = CurrencyChoice::factory()->create(['lot_owner_id' => $first->id, 'currency' => 'alternative', 'effective_from' => '2020-01-01']);
    LotOwner::moveInvoiceTickTo($second->fresh());

    $this->get("/register/lots/{$first->lot_id}")->assertOk()
        ->assertSee("/register/currency-choices/{$choice->id}/withdraw", false)
        ->assertDontSee("/register/lot-owners/{$first->id}/currency", false);
});

it('withdraws a mistaken choice with a reason', function () {
    currencyEditor();
    $owner = currencyOwner();
    $choice = CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id]);

    $this->post("/register/currency-choices/{$choice->id}/withdraw", ['reason' => 'Wrong owner'])
        ->assertRedirect("/register/lots/{$owner->lot_id}")->assertSessionHasNoErrors();

    expect($choice->fresh()->withdrawn_at)->not->toBeNull()->and($choice->fresh()->withdrawal_reason)->toBe('Wrong owner');
});

it('lets only the secretary and treasurer record a choice', function () {
    currencyEditor(AccessLevel::Bookkeeper);
    $owner = currencyOwner();

    $this->post("/register/lot-owners/{$owner->id}/currency", ['currency' => 'dollars', 'effective_from' => '2027-01-01'])->assertForbidden();
});

it('shows the choice in force, its history and the form on the lot page', function () {
    currencyEditor();
    altCurrencyNamed();
    $owner = currencyOwner();
    CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'currency' => 'dollars', 'effective_from' => '2020-01-01']);
    CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'currency' => 'alternative', 'effective_from' => '2025-01-01']);

    $this->get("/register/lots/{$owner->lot_id}")->assertOk()
        ->assertSeeText('Work hours paid in Sapphs since 1 Jan 2025')
        ->assertSeeText('Dollars from 1 Jan 2020')
        ->assertSee("/register/lot-owners/{$owner->id}/currency", false)
        ->assertSee('<option value="alternative"', false);
});

it('says when an owner has not chosen yet, and when the currency has no name', function () {
    currencyEditor();
    $owner = currencyOwner();

    $this->get("/register/lots/{$owner->lot_id}")->assertOk()
        ->assertSeeText('Work hours currency not recorded')
        ->assertSeeText('wh.alt_currency_name');
});

it('keeps the currency choice off the lot page for a resident', function () {
    altCurrencyNamed();
    $owner = currencyOwner();
    $owner->contact->update(['access_level' => AccessLevel::Neighbour]);
    CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'currency' => 'alternative']);
    $this->actingAs($owner->contact->fresh());

    $this->get("/register/lots/{$owner->lot_id}")->assertOk()->assertDontSeeText('Work hours paid in');
});
