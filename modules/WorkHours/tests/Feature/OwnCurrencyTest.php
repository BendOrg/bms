<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Obligations\OwnCurrency;
use Tests\Support\WorkHoursRulesFixture;

// The owner who receives the invoices chooses dollars or the alternative currency themselves (#475).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00', 'Australia/Sydney'));
    WorkHoursRulesFixture::save();
});

function owcuOwner(string $from = '2020-01-01', ?Lot $lot = null): LotOwner
{
    return LotOwner::factory()->create([
        'lot_id' => ($lot ?? Lot::factory()->create())->id, 'owned_from' => $from,
        'contact_id' => Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()])->id,
    ]);
}

it('counts from the start of the period when nothing is billed yet, never from the day of the click', function () {
    $owner = owcuOwner();
    $this->actingAs($owner->contact)->followingRedirects()->get('/me')->assertOk()->assertSee("/work-hours/my-currency/{$owner->id}", false);

    $this->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'alternative'])
        ->assertRedirect("/register/lots/{$owner->lot_id}#owner-{$owner->id}")->assertSessionHas('status', 'Saved. You pay work hours in Sapphs.');

    $choice = CurrencyChoice::sole();
    expect($choice->currency)->toBe('alternative')->and($choice->effective_from->toDateString())->toBe('2027-01-01');
});

it('counts for every period not billed yet, and leaves the billed ones alone', function () {
    $owner = owcuOwner();
    (new PeriodBill)->forceFill(['period_start' => '2026-01-01', 'period_end' => '2026-06-30', 'hours' => 0, 'amount' => 0, 'billed_by' => $owner->contact_id])->save();

    $this->actingAs($owner->contact)->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'dollars'])->assertSessionHasNoErrors();

    expect(CurrencyChoice::sole()->effective_from->toDateString())->toBe('2026-07-01');
});

it('starts with the ownership when that began later', function () {
    $owner = owcuOwner('2027-01-20');
    $this->actingAs($owner->contact)->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'dollars'])->assertSessionHasNoErrors();

    expect(CurrencyChoice::sole()->effective_from->toDateString())->toBe('2027-01-20');
});

it('replaces an open choice when the owner chooses again, and does nothing when the choice is the same', function () {
    $owner = owcuOwner();
    CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'currency' => 'dollars', 'effective_from' => '2020-01-01']);
    $later = CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'currency' => 'dollars', 'effective_from' => '2027-02-01']);
    $this->actingAs($owner->contact);

    $this->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'alternative'])->assertSessionHasNoErrors();
    $this->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'alternative'])->assertSessionHasNoErrors();
    expect($later->fresh()->withdrawal_reason)->toBe(OwnCurrency::REPLACED)
        ->and(CurrencyChoice::current()->orderBy('effective_from')->pluck('currency')->all())->toBe(['dollars', 'alternative']);

    $this->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'dollars'])->assertSessionHasNoErrors();
    expect(CurrencyChoice::inForce($owner->id, '2027-06-30')->currency)->toBe('dollars')->and(CurrencyChoice::query()->count())->toBe(4);
});

it('refuses anyone but the owner who receives the invoices, and an unknown currency', function () {
    $owner = owcuOwner();
    $coOwner = owcuOwner('2021-01-01', $owner->lot);

    $this->actingAs($coOwner->contact)->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'dollars'])->assertNotFound();
    $this->post("/work-hours/my-currency/{$coOwner->id}", ['currency' => 'dollars'])->assertSessionHasErrors('currency');
    $this->actingAs($owner->contact)->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'bitcoin'])->assertSessionHasErrors('currency');
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->post("/work-hours/my-currency/{$owner->id}", ['currency' => 'dollars'])->assertForbidden();

    expect(CurrencyChoice::query()->count())->toBe(0);
});
