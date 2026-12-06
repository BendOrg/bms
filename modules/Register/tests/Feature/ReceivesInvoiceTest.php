<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Person;

uses(RefreshDatabase::class);

function invoiceEditor(AccessLevel $level = AccessLevel::Secretary): Contact
{
    $user = Contact::factory()->level($level)->create();
    test()->actingAs($user);

    return $user;
}

function ownerOf(Lot $lot, string $from = '2020-01-01', string $first = 'Made-up'): LotOwner
{
    return LotOwner::factory()->create([
        'lot_id' => $lot->id,
        'person_id' => Person::factory()->create(['first_name' => $first, 'last_name' => 'Owner'])->id,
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
    $buyer = Person::factory()->create(['first_name' => 'Buyer', 'last_name' => 'Owner']);

    $this->post("/register/lots/{$lot->id}/owners", [
        'mode' => 'replace', 'owner_kind' => 'person', 'person_id' => $buyer->id, 'owned_from' => '2025-03-01',
    ])->assertSessionHasNoErrors();

    $new = LotOwner::current()->where('lot_id', $lot->id)->where('person_id', $buyer->id)->firstOrFail();
    expect($new->receives_invoice)->toBeTrue()->and(tickedOn($lot))->toBe([$new->id])
        ->and($old->fresh()->owned_to->toDateString())->toBe('2025-03-01');
});

it('keeps the tick on a sole owner whose ownership ends', function () {
    invoiceEditor();
    $lot = Lot::factory()->create();
    $only = ownerOf($lot);

    $this->post("/register/lot-owners/{$only->id}/end", ['owned_to' => '2024-01-01'])->assertSessionHasNoErrors();

    expect($only->fresh()->receives_invoice)->toBeTrue();
});

it('gives a Neighbour 403 on the route and changes nothing', function () {
    invoiceEditor(AccessLevel::Neighbour);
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
