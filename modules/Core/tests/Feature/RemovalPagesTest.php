<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Privacy\Removals;
use Tests\Support\PolicyFixture;
use Tests\Support\RemovalFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
});

function rmPagePerson(): Contact
{
    return Contact::factory()->create(['first_name' => 'Zebedee', 'last_name' => 'Quux', 'email' => 'zq@example.test']);
}

it('refuses every removal route to someone without the ability, the auditor included', function () {
    $person = rmPagePerson();
    $request = RemovalFixture::request($person);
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
    $this->actingAs($auditor)->get('/removals')->assertOk();
    $this->actingAs($resident);
    $this->get('/removals')->assertForbidden();
    expect($request->fresh()->status)->toBe('asked');
});

it('lets Finance settle the bills of a waiting request and refuses the Admin Team', function () {
    $request = RemovalFixture::request(rmPagePerson(), 'waiting');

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
        ->assertSeeText('once you no longer live here and have handed over any role you hold')
        ->assertSeeTextInOrder(['Straight away:', 'your log-in', 'Later:', 'your name, email and addresses', 'until all your bills are paid', 'for some years after you leave'])
        ->assertSeeText('You can change your mind until the officers confirm the request.');
    $this->post('/me/removal')->assertRedirect();

    $request = RemovalRequest::query()->where('contact_id', $person->id)->firstOrFail();
    expect($request->status)->toBe('asked')->and($request->asked_how)->toBe('on_page');
    $this->get('/me')->assertSee("request is number {$request->id}")->assertDontSee('Ask Bend to remove my data');
});

it('lets an auditor ask for their own removal, and nobody else\'s', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();

    $this->actingAs($auditor)->get('/me')->assertSee('Ask Bend to remove my data');
    $this->post('/me/removal', ['asked_how' => 'paper'])->assertRedirect();

    $request = RemovalRequest::query()->where('contact_id', $auditor->id)->firstOrFail();
    expect($request->status)->toBe('asked')->and($request->asked_how)->toBe('on_page');
});

it('shows a refused ask on My details', function () {
    $person = rmPagePerson();
    RemovalFixture::request($person);

    $this->actingAs($person)->from('/me')->post('/me/removal')->assertSessionHasErrors('removal')->assertRedirect('/me');
    $this->followingRedirects()->get('/me')->assertDontSee('There is already an open request');
    $this->followingRedirects()->from('/me')->post('/me/removal')->assertSee('There is already an open request');
});

it('keeps a carer from withdrawing what the person asked for themselves', function () {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->child($carer)->create();
    $request = RemovalFixture::request($child);

    $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()->assertDontSee('Withdraw the request');
    $this->post("/removals/{$request->id}/withdraw", ['reason' => 'Not what we want'])->assertForbidden();
    expect($request->fresh()->status)->toBe('asked');

    expect(Removals::mayWithdraw($request, $child))->toBeTrue();
    $officer = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($officer)->post("/removals/{$request->id}/withdraw", ['reason' => 'Asked by mistake'])->assertRedirect();
    expect($request->fresh()->status)->toBe('withdrawn');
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
    $request = RemovalFixture::request($person, 'asked');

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
    $request = RemovalFixture::request($person, 'waiting');
    $request->forceFill(['status' => 'done'])->save();
    $person->forceFill(['first_name' => null, 'last_name' => null, 'email' => null, 'removed_at' => now(), 'removal_request_id' => $request->id])->save();

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get('/removals')
        ->assertOk()->assertSee("Removed person {$person->id}")->assertSee("#{$request->id}")->assertDontSee('Zebedee');
    $this->get("/contacts/{$person->id}")->assertOk()
        ->assertSee("Removed person {$person->id}")->assertSee("This person's data was removed on request #{$request->id}.", false)
        ->assertDontSee('Zebedee');
    $this->actingAs(Contact::factory()->create())->get("/contacts/{$person->id}")->assertNotFound();
});

it('lets officers remove the data of a withdrawn contact, and keeps others out', function () {
    $person = rmPagePerson();
    $person->withdraw('Made-up: typed twice');
    $officer = Contact::factory()->inGroup('admin-team')->create();
    $other = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get("/contacts/{$person->id}")->assertNotFound();
    $this->post("/contacts/{$person->id}/removal", ['asked_how' => 'email'])->assertNotFound();

    $this->actingAs($officer)->get("/contacts/{$person->id}")->assertOk()->assertSee('Remove this person\'s data', false)->assertSee('withdrawn');
    $this->post("/contacts/{$person->id}/removal", ['asked_how' => 'email'])->assertRedirect();
    $request = RemovalRequest::query()->where('contact_id', $person->id)->sole();
    expect($request->asked_how)->toBe('email');

    $this->post("/removals/{$request->id}/prepare")->assertRedirect();
    $this->actingAs($other)->post("/removals/{$request->id}/confirm")->assertRedirect();

    expect($request->fresh()->status)->toBe('done')->and($person->fresh()->isRemoved())->toBeTrue();
});

it('asks where the bills were settled in a pop-up that a button opens, and opens it again when refused', function () {
    $request = RemovalFixture::request(rmPagePerson(), 'waiting');
    $this->partialMock(PersonalDataRegistry::class, fn ($mock) => $mock->shouldReceive('needsBillsStatement')->andReturn(true));
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());
    $id = "bills-settled-{$request->id}";

    $html = $this->get('/removals')->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"{$id}\"")
        ->and(Str::between($html, "<dialog id=\"{$id}\"", '</dialog>'))->toContain('name="bills_note"');

    $this->followingRedirects()->from('/removals')->post("/removals/{$request->id}/bills-settled", ['bills_note' => '', 'dialog' => $id])
        ->assertOk()->assertSee("<dialog id=\"{$id}\" data-open-on-load", false);
});

it('keeps the removal forms on a contact page behind buttons and opens one again when a save is refused', function () {
    $person = rmPagePerson();
    $this->actingAs(RemovalFixture::officer());
    $page = "/contacts/{$person->id}";
    $outside = fn (string $html): string => preg_replace('#<dialog.*?</dialog>#s', '', $html);

    $html = $this->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="record-removal-request"')->and($outside($html))->not->toContain('name="asked_how"');

    $request = RemovalFixture::request($person);
    $html = $this->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="withdraw-removal-request"')->and($outside($html))->not->toContain('name="reason"');
    $this->followingRedirects()->from($page)->post("/removals/{$request->id}/withdraw", ['reason' => '', 'dialog' => 'withdraw-removal-request'])
        ->assertOk()->assertSee('<dialog id="withdraw-removal-request" data-open-on-load', false);
});
