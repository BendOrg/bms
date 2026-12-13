<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\PersonalDataRegistry;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
});

function rmPagePerson(): Contact
{
    return Contact::factory()->create(['first_name' => 'Zebedee', 'last_name' => 'Quux', 'email' => 'zq@example.test']);
}

function rmPageRequest(Contact $person, string $status = 'asked', ?Contact $preparer = null): RemovalRequest
{
    $request = new RemovalRequest;
    $request->forceFill([
        'contact_id' => $person->id, 'asked_at' => now(), 'asked_how' => 'on_page', 'asked_by' => $person->id,
        'status' => $status, 'prepared_by' => $preparer?->id, 'prepared_at' => $preparer ? now() : null,
    ])->save();

    return $request;
}

it('refuses every removal route to someone without the ability, the auditor included', function () {
    $person = rmPagePerson();
    $request = rmPageRequest($person);
    $auditor = Contact::factory()->inGroup('auditors')->create();
    $resident = Contact::factory()->create();

    foreach ([$auditor, $resident] as $who) {
        $this->actingAs($who);
        $this->post("/removals/{$request->id}/prepare")->assertForbidden();
        $this->post("/removals/{$request->id}/confirm")->assertForbidden();
        $this->post("/removals/{$request->id}/bills-settled", ['bills_note' => 'MYOB'])->assertForbidden();
        $this->post("/removals/{$request->id}/withdraw", ['reason' => 'Mistake'])->assertForbidden();
        $this->post("/contacts/{$person->id}/removal")->assertForbidden();
    }
    $this->actingAs($auditor);
    $this->post('/me/removal')->assertForbidden();
    $this->get('/removals')->assertOk();
    $this->actingAs($resident);
    $this->get('/removals')->assertForbidden();
    expect($request->fresh()->status)->toBe('asked');
});

it('lets Finance settle the bills of a waiting request and refuses the Admin Team', function () {
    $request = rmPageRequest(rmPagePerson(), 'waiting');

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())
        ->post("/removals/{$request->id}/bills-settled", ['bills_note' => 'MYOB 12'])->assertForbidden();
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())
        ->post("/removals/{$request->id}/bills-settled", ['bills_note' => ''])->assertSessionHasErrors('bills_note');
    $this->post("/removals/{$request->id}/bills-settled", ['bills_note' => 'MYOB 12'])->assertRedirect();

    expect($request->fresh()->bills_settled_at)->not->toBeNull();
});

it('lets a person ask on My details, which explains what is kept and that bills come first', function () {
    $person = rmPagePerson();

    $this->actingAs($person)->get('/me')
        ->assertOk()
        ->assertSee('Ask Bend to remove my data')
        ->assertSee('roll data')
        ->assertSee('Bills come first');
    $this->post('/me/removal')->assertRedirect();

    $request = RemovalRequest::query()->where('contact_id', $person->id)->firstOrFail();
    expect($request->status)->toBe('asked')->and($request->asked_how)->toBe('on_page');
    $this->get('/me')->assertSee("request is number {$request->id}")->assertDontSee('Ask Bend to remove my data');
});

it('lets a carer ask for the person they look after', function () {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->child($carer)->create();

    $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()->assertSee('Ask Bend to remove');
    $this->post("/contacts/{$child->id}/removal")->assertRedirect();

    expect(RemovalRequest::query()->where('contact_id', $child->id)->value('asked_by'))->toBe($carer->id);
    $this->actingAs(Contact::factory()->create())->post("/contacts/{$child->id}/removal")->assertForbidden();
});

it('lets an officer record an email request', function () {
    $person = rmPagePerson();

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())
        ->post("/contacts/{$person->id}/removal", ['asked_how' => 'email'])->assertRedirect();

    expect(RemovalRequest::query()->where('contact_id', $person->id)->value('asked_how'))->toBe('email');
});

it('shows the removal section on the contact page with its blockers and buttons, and hides Confirm from the preparer', function () {
    $person = rmPagePerson();
    $preparer = Contact::factory()->inGroup('admin-team')->create();
    $other = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($other)->get("/contacts/{$person->id}")->assertOk()->assertSee("Remove this person's data", false)->assertSee('Record a request');
    $request = rmPageRequest($person, 'asked');

    $this->actingAs($preparer)->get("/contacts/{$person->id}")->assertSee('Prepare')->assertDontSee('Confirm the removal');
    $this->post("/removals/{$request->id}/prepare")->assertRedirect();
    $this->get("/contacts/{$person->id}")->assertDontSee('Confirm the removal')->assertSee('a different officer confirms it');
    $this->post("/removals/{$request->id}/confirm")->assertForbidden();
    expect($request->fresh()->status)->toBe('prepared');

    $this->actingAs($other)->get("/contacts/{$person->id}")->assertSee('Confirm the removal');
    $this->post("/removals/{$request->id}/confirm")->assertRedirect();
    expect($request->fresh()->status)->not->toBe('prepared');
});

it('lists the blockers and their ways through on the contact page', function () {
    $person = rmPagePerson();
    $admin = Contact::factory()->systemAdmin()->create();
    $blockers = app(PersonalDataRegistry::class)->blockers($admin);
    expect($blockers)->not->toBeEmpty();

    $viewer = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($viewer)->get("/contacts/{$admin->id}")->assertSee($blockers[0]->message)->assertSee($blockers[0]->wayThrough);
});

it('shows a removed person only by number, and keeps the contact page for those who see the register', function () {
    $person = rmPagePerson();
    $request = rmPageRequest($person, 'waiting');
    $request->forceFill(['status' => 'done'])->save();
    $person->forceFill(['first_name' => null, 'last_name' => null, 'email' => null, 'removed_at' => now(), 'removal_request_id' => $request->id])->save();

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get('/removals')
        ->assertOk()->assertSee("Removed person {$person->id}")->assertSee("#{$request->id}")->assertDontSee('Zebedee');
    $this->get("/contacts/{$person->id}")->assertOk()
        ->assertSee("Removed person {$person->id}")->assertSee("This person's data was removed on request #{$request->id}.", false)
        ->assertDontSee('Zebedee');
    $this->actingAs(Contact::factory()->create())->get("/contacts/{$person->id}")->assertNotFound();
});

it('lists requests waiting for their bills first', function () {
    $first = rmPageRequest(rmPagePerson(), 'asked');
    $waiting = rmPageRequest(Contact::factory()->create(['first_name' => 'Wanda', 'last_name' => 'Waite']), 'waiting');
    $last = rmPageRequest(Contact::factory()->create(), 'asked');

    $html = $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/removals')->assertOk()->assertSee('All bills settled')->getContent();

    expect(strpos($html, "#{$waiting->id}"))->toBeLessThan(strpos($html, "#{$last->id}"))
        ->and(strpos($html, "#{$waiting->id}"))->toBeLessThan(strpos($html, "#{$first->id}"));
});

it('shows the hint under reason and note fields, but not on the contact\'s own notes', function () {
    $hint = "Don't name people here; it stays after they leave.";
    $request = rmPageRequest(rmPagePerson(), 'asked');
    $officer = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($officer)->get("/contacts/{$request->contact_id}")->assertSee($hint, false);
    $this->get("/contacts/{$request->contact_id}/edit")->assertOk()->assertDontSee($hint, false)->assertSee('Notes for staff');
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/removals')->assertDontSee($hint, false);
    rmPageRequest(Contact::factory()->create(), 'waiting');
    $this->get('/removals')->assertSee($hint, false);
});

it('does not offer a person whose removal is waiting, and refuses them in a form', function () {
    $waiting = Contact::factory()->create(['first_name' => 'Wanda', 'last_name' => 'Waite']);
    rmPageRequest($waiting, 'waiting');
    $fine = Contact::factory()->create(['first_name' => 'Fiona', 'last_name' => 'Fine']);
    $admin = Contact::factory()->inGroup('admin-team', 'finance-team')->create();

    $this->actingAs($admin)->get('/work-hours/exemptions')->assertOk()->assertSee('Fiona')->assertDontSee('Wanda');
    $this->post('/work-hours/exemptions', ['contact_id' => $waiting->id, 'from' => '2027-01-01', 'to' => '', 'share' => '0.5', 'decision_ref' => 'CC 3 Mar 2027'])
        ->assertSessionHasErrors('contact_id');
    $cared = Contact::factory()->create();
    $this->post("/contacts/{$cared->id}/carers", ['carer_contact_id' => $waiting->id, 'from' => '2027-01-01'])->assertSessionHasErrors('carer_contact_id');
    expect($fine->id)->toBeInt();
});
