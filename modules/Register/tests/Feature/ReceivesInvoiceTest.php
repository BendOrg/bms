<?php

use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\OwnerChange;

function riInvoiceEditor(string $level = 'admin-team'): Contact
{
    $user = Contact::factory()->inGroup($level)->create();
    test()->actingAs($user);

    return $user;
}

function riOwnerOf(Lot $lot, string $from = '2020-01-01', string $first = 'Made-up'): LotOwner
{
    return LotOwner::factory()->create([
        'lot_id' => $lot->id,
        'contact_id' => Contact::factory()->create(['first_name' => $first, 'last_name' => 'Owner'])->id,
        'owned_from' => $from,
    ]);
}

function riTickedOn(Lot $lot): array
{
    return LotOwner::currentOwnersOf($lot->id)->where('receives_invoice', true)->orderBy('id')->pluck('id')->all();
}

it('ticks the first owner added to a lot and not the second', function () {
    $lot = Lot::factory()->create();
    $first = riOwnerOf($lot);
    $second = riOwnerOf($lot, '2021-01-01', 'Second');

    expect($first->fresh()->receives_invoice)->toBeTrue()
        ->and($second->fresh()->receives_invoice)->toBeFalse();
});

it('moves the tick so exactly one owner has it, and audits each change', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    $first = riOwnerOf($lot);
    $second = riOwnerOf($lot, '2021-01-01', 'Alex');
    $before = AuditEntry::count();

    $this->post("/register/lots/{$lot->id}/owners/{$second->id}/receives-invoice")
        ->assertRedirect("/register/lots/{$lot->id}")
        ->assertSessionHas('status', 'Invoices for this lot now go to Alex Owner.');

    expect(riTickedOn($lot))->toBe([$second->id]);
    expect(AuditEntry::count() - $before)->toBe(2);
    expect(AuditEntry::where('action', 'update')->where('subject_type', $first->getMorphClass())->where('subject_id', $first->id)->count())->toBe(1);
});

it('is a no-op that keeps the tick when the owner already has it', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    $first = riOwnerOf($lot);
    riOwnerOf($lot, '2021-01-01', 'Alex');
    // The first press confirms the owner BMS had ticked by itself (#475); pressing again changes nothing.
    $this->post("/register/lots/{$lot->id}/owners/{$first->id}/receives-invoice")->assertRedirect();
    $before = AuditEntry::count();

    $this->post("/register/lots/{$lot->id}/owners/{$first->id}/receives-invoice")->assertRedirect();

    expect(riTickedOn($lot))->toBe([$first->id])->and(AuditEntry::count())->toBe($before);
});

it('refuses an owner who is not a current owner of that lot', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    riOwnerOf($lot);
    $elsewhere = riOwnerOf(Lot::factory()->create());
    $ended = riOwnerOf($lot, '2019-01-01', 'Ended');
    $ended->owned_to = '2020-06-01';
    $ended->save();
    $withdrawn = riOwnerOf($lot, '2021-01-01', 'Mistake');
    $withdrawn->withdraw('Entered by mistake');

    foreach ([$elsewhere, $ended, $withdrawn] as $owner) {
        $this->post("/register/lots/{$lot->id}/owners/{$owner->id}/receives-invoice")->assertNotFound();
    }
    expect(LotOwner::current()->where('lot_id', $elsewhere->lot_id)->where('receives_invoice', true)->count())->toBe(1);
});

it('moves the tick to the longest-standing remaining owner when the ticked owner ends', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    $first = riOwnerOf($lot, '2018-01-01');
    $late = riOwnerOf($lot, '2022-01-01', 'Late');
    $long = riOwnerOf($lot, '2019-01-01', 'Long');

    $this->post("/register/lot-owners/{$first->id}/end", ['owned_to' => '2024-01-01'])->assertSessionHasNoErrors();

    expect(riTickedOn($lot))->toBe([$long->id])
        ->and($first->fresh()->receives_invoice)->toBeFalse()
        ->and($late->fresh()->receives_invoice)->toBeFalse();
});

it('moves the tick when the ticked owner is withdrawn and others remain', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    $first = riOwnerOf($lot);
    $second = riOwnerOf($lot, '2021-01-01', 'Second');
    $before = AuditEntry::where('action', 'update')->count();

    $this->post("/register/lot-owners/{$first->id}/withdraw", ['reason' => 'Entered by mistake'])->assertSessionHasNoErrors();

    expect(riTickedOn($lot))->toBe([$second->id]);
    expect(AuditEntry::where('action', 'update')->count() - $before)->toBe(2);
});

it('ticks the new owner after a sale', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    $old = riOwnerOf($lot);
    $buyer = Contact::factory()->create(['first_name' => 'Buyer', 'last_name' => 'Owner']);

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $buyer->id, 'owned_from' => '2025-03-01',
    ])->assertSessionHasNoErrors();

    $new = LotOwner::current()->where('lot_id', $lot->id)->where('contact_id', $buyer->id)->firstOrFail();
    expect($new->receives_invoice)->toBeTrue()->and(riTickedOn($lot))->toBe([$new->id])
        ->and($old->fresh()->owned_to->toDateString())->toBe('2025-03-01');
});

it('keeps the tick on a sole owner whose ownership ends, and no reader takes it for a current one (#191)', function () {
    riInvoiceEditor('finance-team');
    $lot = Lot::factory()->create(['lot_no' => '17']);
    $only = riOwnerOf($lot);

    $this->post("/register/lot-owners/{$only->id}/end", ['owned_to' => '2024-01-01'])->assertSessionHasNoErrors();

    // The tick stays as it was: it said who received the invoices while they owned the lot.
    expect($only->fresh()->receives_invoice)->toBeTrue()
        ->and(riTickedOn($lot))->toBe([]);
    // Nobody receives invoices on the lot page, no blocker stops their removal, and they choose no currency.
    $html = $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->getContent();
    expect(substr_count($html, 'receives invoices'))->toBe(0)
        ->and(collect(app(PersonalDataRegistry::class)->blockers($only->contact))->pluck('key')->all())->not->toContain('invoice-recipient');
    $this->post("/register/lot-owners/{$only->id}/currency", ['currency' => 'dollars', 'effective_from' => '2023-01-01'])
        ->assertSessionHasErrors('currency');
    // A later owner takes the invoices from their first day.
    $next = riOwnerOf($lot, '2025-01-01', 'Next');
    expect($next->fresh()->receives_invoice)->toBeTrue()
        ->and(riTickedOn($lot))->toBe([$next->id]);
});

it('gives a Neighbour 403 on the route and changes nothing', function () {
    riInvoiceEditor('residents');
    $lot = Lot::factory()->create();
    $first = riOwnerOf($lot);
    $second = riOwnerOf($lot, '2021-01-01', 'Second');

    $this->post("/register/lots/{$lot->id}/owners/{$second->id}/receives-invoice")->assertForbidden();

    expect(riTickedOn($lot))->toBe([$first->id]);
});

it('shows "receives invoices" next to the ticked owner on the lot page', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    riOwnerOf($lot, '2020-01-01', 'Ticked');
    riOwnerOf($lot, '2021-01-01', 'Other');

    $html = $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->getContent();

    expect(substr_count($html, 'receives invoices'))->toBe(1);
    expect($html)->toContain("/register/lots/{$lot->id}/owners/");
});

function riDayFromToday(int $days): string
{
    return now()->timezone('Australia/Sydney')->addDays($days)->toDateString();
}

it('keeps the seller as the owner with the tick until a settlement entered ahead (#182)', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    $seller = riOwnerOf($lot, '2020-01-01', 'Seller');
    $buyer = Contact::factory()->create(['first_name' => 'Buyer', 'last_name' => 'Owner']);
    $settles = riDayFromToday(30);

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $buyer->id, 'owned_from' => $settles,
    ])->assertSessionHasNoErrors();

    $new = LotOwner::current()->where('lot_id', $lot->id)->where('contact_id', $buyer->id)->firstOrFail();
    // The seller still owns today and keeps the invoices; the buyer takes them from settlement.
    expect(riTickedOn($lot))->toBe([$seller->id])
        ->and(LotOwner::currentOwnersOf($lot->id)->pluck('id')->all())->toBe([$seller->id])
        ->and($seller->fresh()->owned_to->toDateString())->toBe($settles)
        ->and($new->receives_invoice)->toBeTrue()
        ->and(LotOwner::current()->where('lot_id', $lot->id)->owningOn($settles)->pluck('id')->all())->toBe([$new->id]);

    $html = $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->getContent();
    expect(substr_count($html, 'receives invoices'))->toBe(1)
        ->and($html)->toContain('1 owner now')
        ->and($html)->toContain("/register/lot-owners/{$seller->id}/end");
});

it('lets the seller with a settlement ahead choose a currency and be ended (#182)', function () {
    riInvoiceEditor('finance-team');
    $lot = Lot::factory()->create();
    $seller = riOwnerOf($lot, '2020-01-01', 'Seller');
    riOwnerOf($lot, riDayFromToday(30), 'Buyer');
    $seller->owned_to = riDayFromToday(30);
    $seller->save();

    $this->post("/register/lot-owners/{$seller->id}/currency", ['currency' => 'dollars', 'effective_from' => '2026-01-01'])
        ->assertSessionHasNoErrors();
    $this->post("/register/lot-owners/{$seller->id}/end", ['owned_to' => riDayFromToday(0)])->assertSessionHasNoErrors();

    expect($seller->fresh()->owned_to->toDateString())->toBe(riDayFromToday(0));
});

it('refuses a new owner dated more than a year ahead (#182)', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    $seller = riOwnerOf($lot, '2020-01-01', 'Seller');
    $buyer = Contact::factory()->create();

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'replace', 'owner_kind' => 'existing', 'contact_id' => $buyer->id, 'owned_from' => '2207-03-01',
    ])->assertSessionHasErrors('owned_from');

    expect($seller->fresh()->owned_to)->toBeNull()
        ->and(LotOwner::current()->where('lot_id', $lot->id)->count())->toBe(1);
});

it('leaves the seller the tick when a buyer entered ahead is withdrawn (#182)', function () {
    riInvoiceEditor();
    $lot = Lot::factory()->create();
    riOwnerOf($lot, '2019-01-01', 'Co');
    $seller = riOwnerOf($lot, '2020-01-01', 'Seller');
    LotOwner::moveInvoiceTickTo($seller);
    $buyer = riOwnerOf($lot, riDayFromToday(30), 'Buyer');
    // Entered by hand: the buyer holds the tick from settlement.
    $buyer->receives_invoice = true;
    $buyer->save();

    $this->post("/register/lot-owners/{$buyer->id}/withdraw", ['reason' => 'Sale fell through'])->assertSessionHasNoErrors();

    expect(riTickedOn($lot))->toBe([$seller->id]);
});

it('lets any owner of the lot choose or confirm who pays, listed for the officers, with no approval (#475)', function () {
    $lot = Lot::factory()->create(['lot_no' => 'L5']);
    $first = riOwnerOf($lot);
    $second = riOwnerOf($lot, '2021-01-01', 'Alex');
    $second->contact->forceFill(['login' => LoginKind::User])->save();
    $second->contact->accessGroups()->sync(AccessGroup::where('key', 'residents')->pluck('id'));
    $this->actingAs($second->contact->fresh());
    $url = "/my-lots/{$lot->id}/lot-owners";

    // BMS ticked the first owner by itself: confirming says so, once.
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->assertSee("Yes, that's right")->assertSee('Send the invoices here');
    $this->post("{$url}/{$first->id}/receives-invoice")->assertSessionHas('status', 'Lot L5: the bills go to Made-up Owner.');
    $this->post("{$url}/{$first->id}/receives-invoice");
    expect($first->fresh()->invoice_chosen_at)->not->toBeNull()->and(OwnerChange::where('kind', 'invoice_payer')->count())->toBe(1);
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee("Yes, that's right");

    $this->post("{$url}/{$second->id}/receives-invoice")->assertSessionHasNoErrors();
    expect(riTickedOn($lot))->toBe([$second->id])->and($first->fresh()->invoice_chosen_at)->toBeNull()->and($second->fresh()->invoice_chosen_at)->not->toBeNull();

    // The chosen payer leaves: the tick passes on by itself, so the question is open again.
    $gone = $second->fresh();
    $gone->owned_to = LotOwner::today();
    $gone->save();
    expect(riTickedOn($lot))->toBe([$first->id])->and($first->fresh()->invoice_chosen_at)->toBeNull();
});

it('does not let a tenant, or the owner of another lot, choose who pays (#475)', function () {
    $lot = Lot::factory()->create();
    $owner = riOwnerOf($lot);
    $other = riOwnerOf(Lot::factory()->create());
    $resident = Contact::factory()->inGroup('residents')->create();

    $this->actingAs($resident)->post("/my-lots/{$lot->id}/lot-owners/{$owner->id}/receives-invoice")->assertForbidden();
    $mine = LotOwner::factory()->create(['contact_id' => $resident->id, 'lot_id' => Lot::factory()->create()->id, 'owned_from' => '2020-01-01']);
    $this->post("/my-lots/{$mine->lot_id}/lot-owners/{$other->id}/receives-invoice")->assertNotFound();
});
