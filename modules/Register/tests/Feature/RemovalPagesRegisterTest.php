<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Occupancy;
use Tests\Support\RemovalFixture;

// The removal pages with Register's carers and bills (#142: moved from Core's RemovalPagesTest).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    RemovalFixture::keepYears();
});

/** Gives the person a household's bills in the past, so their removal waits for Finance Team. */
function rprBilled(Contact $person): Contact
{
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2020-01-01', 'moved_out' => '2026-06-01', 'receives_bills' => true]);

    return $person;
}

it('lets a current carer withdraw what they asked, and refuses an ended carer for both asking and withdrawing', function () {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->child($carer)->create();
    $request = RemovalFixture::request($child, askedBy: $carer);

    $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()->assertSee('Withdraw the request');
    $this->post("/removals/{$request->id}/withdraw", ['reason' => 'Asked by mistake'])->assertRedirect();
    expect($request->fresh()->status)->toBe('withdrawn');

    $former = Contact::factory()->create();
    $other = Contact::factory()->create();
    CarerLink::factory()->create(['contact_id' => $other->id, 'carer_contact_id' => $former->id, 'from' => '2020-01-01', 'to' => '2021-01-01']);
    $open = RemovalFixture::request($other, askedBy: $former);
    $this->actingAs($former)->post("/contacts/{$other->id}/removal")->assertForbidden();
    $this->post("/removals/{$open->id}/withdraw", ['reason' => 'Changed my mind'])->assertForbidden();
    expect($open->fresh()->status)->toBe('asked');
});

it('lists requests waiting for their bills first', function () {
    $first = RemovalFixture::request(RemovalFixture::person(), 'asked');
    $waiting = RemovalFixture::request(rprBilled(Contact::factory()->create(['first_name' => 'Wanda', 'last_name' => 'Waite'])), 'waiting');
    RemovalFixture::request(Contact::factory()->create(), 'waiting');
    $last = RemovalFixture::request(Contact::factory()->create(), 'asked');

    $html = $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/removals')->assertOk()->assertSee('All bills settled')->getContent();

    // "#12" must not match inside "#123", so look for the whole number (the flake seen on 17 Dec).
    $at = function (int $id) use ($html): int {
        expect(preg_match('/#'.$id.'(?!\d)/', $html, $m, PREG_OFFSET_CAPTURE))->toBe(1);

        return $m[0][1];
    };
    expect($at($waiting->id))->toBeLessThan($at($last->id))
        ->and($at($waiting->id))->toBeLessThan($at($first->id));
});

it('shows the hint under reason and note fields, but not on the contact\'s own notes', function () {
    $hint = "Don't name people here; it stays after they leave.";
    $request = RemovalFixture::request(RemovalFixture::person(), 'asked');
    $officer = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($officer)->get("/contacts/{$request->contact_id}")->assertSee($hint, false);
    $this->get("/contacts/{$request->contact_id}/edit")->assertOk()->assertDontSee($hint, false)->assertSee('Notes for staff');
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/removals')->assertDontSee($hint, false);
    RemovalFixture::request(rprBilled(Contact::factory()->create()), 'waiting');
    $this->get('/removals')->assertSee($hint, false);
});
