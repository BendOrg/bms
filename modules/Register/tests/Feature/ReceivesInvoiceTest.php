<?php

use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;

function invoiceEditor(string $level = 'admin-team'): Contact
{
    $user = Contact::factory()->inGroup($level)->create();
    test()->actingAs($user);

    return $user;
}

function ownerOf(Lot $lot, string $from = '2020-01-01', string $first = 'Made-up'): LotOwner
{
    return LotOwner::factory()->create([
        'lot_id' => $lot->id,
        'contact_id' => Contact::factory()->create(['first_name' => $first, 'last_name' => 'Owner'])->id,
        'owned_from' => $from,
    ]);
}

function tickedOn(Lot $lot): array
{
    return LotOwner::currentOwnersOf($lot->id)->where('receives_invoice', true)->orderBy('id')->pluck('id')->all();
}

it('ticks the first owner added to a lot and not the second', function () {
    $lot = Lot::factory()->create();
    $first = ownerOf($lot);
    $second = ownerOf($lot, '2021-01-01', 'Second');

    expect($first->fresh()->receives_invoice)->toBeTrue()
        ->and($second->fresh()->receives_invoice)->toBeFalse();
});

it('moves the tick so exactly one owner has it, and audits each change', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    $first = ownerOf($lot);
    $second = ownerOf($lot, '2021-01-01', 'Alex');
    $before = AuditEntry::count();

    $this->post("/register/lots/{$lot->id}/owners/{$second->id}/receives-invoice")
        ->assertRedirect("/register/lots/{$lot->id}")
        ->assertSessionHas('status', 'Invoices for this lot now go to Alex Owner.');

    expect(tickedOn($lot))->toBe([$second->id]);
    expect(AuditEntry::count() - $before)->toBe(2);
    expect(AuditEntry::where('action', 'update')->where('subject_type', $first->getMorphClass())->where('subject_id', $first->id)->count())->toBe(1);
});

it('is a no-op that keeps the tick when the owner already has it', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    $first = ownerOf($lot);
    ownerOf($lot, '2021-01-01', 'Alex');
    $before = AuditEntry::count();

    $this->post("/register/lots/{$lot->id}/owners/{$first->id}/receives-invoice")->assertRedirect();

    expect(tickedOn($lot))->toBe([$first->id])->and(AuditEntry::count())->toBe($before);
});

it('refuses an owner who is not a current owner of that lot', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    ownerOf($lot);
    $elsewhere = ownerOf(Lot::factory()->create());
    $ended = ownerOf($lot, '2019-01-01', 'Ended');
    $ended->owned_to = '2020-06-01';
    $ended->save();
    $withdrawn = ownerOf($lot, '2021-01-01', 'Mistake');
    $withdrawn->withdraw('Entered by mistake');

    foreach ([$elsewhere, $ended, $withdrawn] as $owner) {
        $this->post("/register/lots/{$lot->id}/owners/{$owner->id}/receives-invoice")->assertNotFound();
    }
    expect(LotOwner::current()->where('lot_id', $elsewhere->lot_id)->where('receives_invoice', true)->count())->toBe(1);
});

it('moves the tick to the longest-standing remaining owner when the ticked owner ends', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    $first = ownerOf($lot, '2018-01-01');
    $late = ownerOf($lot, '2022-01-01', 'Late');
    $long = ownerOf($lot, '2019-01-01', 'Long');

    $this->post("/register/lot-owners/{$first->id}/end", ['owned_to' => '2024-01-01'])->assertSessionHasNoErrors();

    expect(tickedOn($lot))->toBe([$long->id])
        ->and($first->fresh()->receives_invoice)->toBeFalse()
        ->and($late->fresh()->receives_invoice)->toBeFalse();
});

it('moves the tick when the ticked owner is withdrawn and others remain', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    $first = ownerOf($lot);
    $second = ownerOf($lot, '2021-01-01', 'Second');
    $before = AuditEntry::where('action', 'update')->count();

    $this->post("/register/lot-owners/{$first->id}/withdraw", ['reason' => 'Entered by mistake'])->assertSessionHasNoErrors();

    expect(tickedOn($lot))->toBe([$second->id]);
    expect(AuditEntry::where('action', 'update')->count() - $before)->toBe(2);
});

it('ticks the new owner after a sale', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    $old = ownerOf($lot);
    $buyer = Contact::factory()->create(['first_name' => 'Buyer', 'last_name' => 'Owner']);

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $buyer->id, 'owned_from' => '2025-03-01',
    ])->assertSessionHasNoErrors();

    $new = LotOwner::current()->where('lot_id', $lot->id)->where('contact_id', $buyer->id)->firstOrFail();
    expect($new->receives_invoice)->toBeTrue()->and(tickedOn($lot))->toBe([$new->id])
        ->and($old->fresh()->owned_to->toDateString())->toBe('2025-03-01');
});

it('keeps the tick on a sole owner whose ownership ends, and no reader takes it for a current one (#191)', function () {
    invoiceEditor('finance-team');
    $lot = Lot::factory()->create(['lot_no' => '17']);
    $only = ownerOf($lot);

    $this->post("/register/lot-owners/{$only->id}/end", ['owned_to' => '2024-01-01'])->assertSessionHasNoErrors();

    // The tick stays as it was: it said who received the invoices while they owned the lot.
    expect($only->fresh()->receives_invoice)->toBeTrue()
        ->and(tickedOn($lot))->toBe([]);
    // Nobody receives invoices on the lot page, no blocker stops their removal, and they choose no currency.
    $html = $this->get("/register/lots/{$lot->id}")->assertOk()->getContent();
    expect(substr_count($html, 'receives invoices'))->toBe(0)
        ->and(collect(app(PersonalDataRegistry::class)->blockers($only->contact))->pluck('key')->all())->not->toContain('invoice-recipient');
    $this->post("/register/lot-owners/{$only->id}/currency", ['currency' => 'dollars', 'effective_from' => '2023-01-01'])
        ->assertSessionHasErrors('currency');
    // A later owner takes the invoices from their first day.
    $next = ownerOf($lot, '2025-01-01', 'Next');
    expect($next->fresh()->receives_invoice)->toBeTrue()
        ->and(tickedOn($lot))->toBe([$next->id]);
});

it('gives a Neighbour 403 on the route and changes nothing', function () {
    invoiceEditor('residents');
    $lot = Lot::factory()->create();
    $first = ownerOf($lot);
    $second = ownerOf($lot, '2021-01-01', 'Second');

    $this->post("/register/lots/{$lot->id}/owners/{$second->id}/receives-invoice")->assertForbidden();

    expect(tickedOn($lot))->toBe([$first->id]);
});

it('shows "receives invoices" next to the ticked owner on the lot page', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    ownerOf($lot, '2020-01-01', 'Ticked');
    ownerOf($lot, '2021-01-01', 'Other');

    $html = $this->get("/register/lots/{$lot->id}")->assertOk()->getContent();

    expect(substr_count($html, 'receives invoices'))->toBe(1);
    expect($html)->toContain("/register/lots/{$lot->id}/owners/");
});

function dayFromToday(int $days): string
{
    return now()->timezone('Australia/Sydney')->addDays($days)->toDateString();
}

it('keeps the seller as the owner with the tick until a settlement entered ahead (#182)', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    $seller = ownerOf($lot, '2020-01-01', 'Seller');
    $buyer = Contact::factory()->create(['first_name' => 'Buyer', 'last_name' => 'Owner']);
    $settles = dayFromToday(30);

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $buyer->id, 'owned_from' => $settles,
    ])->assertSessionHasNoErrors();

    $new = LotOwner::current()->where('lot_id', $lot->id)->where('contact_id', $buyer->id)->firstOrFail();
    // The seller still owns today and keeps the invoices; the buyer takes them from settlement.
    expect(tickedOn($lot))->toBe([$seller->id])
        ->and(LotOwner::currentOwnersOf($lot->id)->pluck('id')->all())->toBe([$seller->id])
        ->and($seller->fresh()->owned_to->toDateString())->toBe($settles)
        ->and($new->receives_invoice)->toBeTrue()
        ->and(LotOwner::current()->where('lot_id', $lot->id)->owningOn($settles)->pluck('id')->all())->toBe([$new->id]);

    $html = $this->get("/register/lots/{$lot->id}")->assertOk()->getContent();
    expect(substr_count($html, 'receives invoices'))->toBe(1)
        ->and($html)->toContain('1 owner now')
        ->and($html)->toContain("/register/lot-owners/{$seller->id}/end");
});

it('lets the seller with a settlement ahead choose a currency and be ended (#182)', function () {
    invoiceEditor('finance-team');
    $lot = Lot::factory()->create();
    $seller = ownerOf($lot, '2020-01-01', 'Seller');
    ownerOf($lot, dayFromToday(30), 'Buyer');
    $seller->owned_to = dayFromToday(30);
    $seller->save();

    $this->post("/register/lot-owners/{$seller->id}/currency", ['currency' => 'dollars', 'effective_from' => '2026-01-01'])
        ->assertSessionHasNoErrors();
    $this->post("/register/lot-owners/{$seller->id}/end", ['owned_to' => dayFromToday(0)])->assertSessionHasNoErrors();

    expect($seller->fresh()->owned_to->toDateString())->toBe(dayFromToday(0));
});

it('refuses a new owner dated more than a year ahead (#182)', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    $seller = ownerOf($lot, '2020-01-01', 'Seller');
    $buyer = Contact::factory()->create();

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $buyer->id, 'owned_from' => '2207-03-01',
    ])->assertSessionHasErrors('owned_from');

    expect($seller->fresh()->owned_to)->toBeNull()
        ->and(LotOwner::current()->where('lot_id', $lot->id)->count())->toBe(1);
});

it('leaves the seller the tick when a buyer entered ahead is withdrawn (#182)', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    ownerOf($lot, '2019-01-01', 'Co');
    $seller = ownerOf($lot, '2020-01-01', 'Seller');
    LotOwner::moveInvoiceTickTo($seller);
    $buyer = ownerOf($lot, dayFromToday(30), 'Buyer');
    // Entered by hand: the buyer holds the tick from settlement.
    $buyer->receives_invoice = true;
    $buyer->save();

    $this->post("/register/lot-owners/{$buyer->id}/withdraw", ['reason' => 'Sale fell through'])->assertSessionHasNoErrors();

    expect(tickedOn($lot))->toBe([$seller->id]);
});
