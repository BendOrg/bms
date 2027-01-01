<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\LoginKind;
use Modules\Core\Mail\ConfirmLoginEmail;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Register\Http\Middleware\WelcomeFirst;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;

/** $level is a starter group key, or 'leaving-user' for a former resident in no group. */
function editSelf(string $level = 'residents', array $attributes = []): Contact
{
    return ($level === 'leaving-user' ? Contact::factory()->leavingUser() : Contact::factory()->inGroup($level))->create($attributes + [
        'first_name' => 'Made-up', 'last_name' => 'Neighbour', 'email' => 'self@example.test',
        'notes' => 'A made-up note',
    ]);
}

it('lets a resident change their own phone, mobile and address, and keeps the log-in email', function () {
    Mail::fake();
    $me = editSelf();

    // The same address in other letters is no change; a log-in's email moves only on /me/email (#155).
    $this->actingAs($me)->patch('/me', [
        'email' => 'Self@Example.test', 'phone' => '0400 111 222', 'mobile' => '0411 222 333', 'address' => '1 Example Street',
    ])->assertRedirect('/me')->assertSessionHasNoErrors();

    $me->refresh();
    expect($me->phone)->toBe('0400 111 222')->and($me->mobile)->toBe('0411 222 333')
        ->and($me->address)->toBe('1 Example Street')->and($me->email)->toBe('self@example.test');
    Mail::assertNothingSent();

    $entries = AuditEntry::where('subject_type', Contact::class)->where('subject_id', $me->id)->where('user_id', $me->id)->get();
    expect($entries->where('action', 'update')->isNotEmpty())->toBeTrue()
        ->and(json_encode($entries->map->afterShown()))->toContain('0400 111 222')->toContain('1 Example Street');
});

it('lets a carer change the same details for the person they look after', function () {
    Mail::fake();
    $carer = editSelf();
    $child = Contact::factory()->child($carer)->create(['first_name' => 'Little', 'last_name' => 'One']);

    $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()->assertSee('Little')->assertSee('name="email"', false);
    $this->patch("/me?person={$child->id}", [
        'email' => 'Little@Example.test', 'phone' => '0400 555 666', 'mobile' => '0411 555 666', 'address' => '2 Example Street',
    ])->assertRedirect("/me?person={$child->id}")->assertSessionHasNoErrors();

    $child->refresh();
    expect($child->phone)->toBe('0400 555 666')->and($child->mobile)->toBe('0411 555 666')
        ->and($child->address)->toBe('2 Example Street')->and($child->email)->toBe('little@example.test');
    // The change is the carer's, under their own name.
    expect(AuditEntry::where('subject_type', Contact::class)->where('subject_id', $child->id)->where('action', 'update')->latest('id')->first()->user_id)
        ->toBe($carer->id);
    Mail::assertNothingSent();
});

it('keeps the log-in email of a looked-after person with a log-in out of the carer\'s reach', function () {
    Mail::fake();
    $carer = editSelf();
    $teen = Contact::factory()->inGroup('residents')->caredForBy($carer)->create(['email' => 'teen@example.test', 'phone' => '1']);

    $this->actingAs($carer)->get("/me?person={$teen->id}")->assertOk()
        ->assertSee('teen@example.test')->assertDontSee('name="email"', false)
        ->assertSee('changes it');

    $this->patch("/me?person={$teen->id}", ['email' => 'carer-controlled@example.test', 'phone' => '2'])->assertSessionHasNoErrors();

    expect($teen->fresh()->email)->toBe('teen@example.test')->and($teen->fresh()->phone)->toBe('2');
    Mail::assertNothingSent();
});

it('lets a resident change their own name', function () {
    $me = editSelf();

    $this->actingAs($me)->patch('/me', [
        'first_name' => ' Changed ', 'last_name' => 'Name', 'birth_date' => '1981-03-04', 'email' => 'self@example.test',
    ])->assertRedirect('/me')->assertSessionHasNoErrors();

    $me->refresh();
    expect($me->first_name)->toBe('Changed')->and($me->last_name)->toBe('Name');
    $entry = AuditEntry::where('subject_type', Contact::class)->where('subject_id', $me->id)->where('action', 'update')->latest('id')->first();
    expect($entry->user_id)->toBe($me->id)->and(json_encode($entry->afterShown()))->toContain('Changed')->not->toContain('1981');
});

it('refuses a blank name', function () {
    $me = editSelf();

    $this->actingAs($me)->patch('/me', ['first_name' => '', 'last_name' => 'Name'])->assertSessionHasErrors(['first_name']);
    expect($me->fresh()->first_name)->toBe('Made-up');
});

it('ignores log-in, notes and organisation name in a self-edit', function () {
    $me = editSelf(attributes: ['organisation_name' => null]);
    $crafted = [
        'login' => 'system_admin', 'notes' => 'Changed note', 'organisation_name' => 'Made-up Trust',
        'phone' => '0400 999 000', 'email' => 'self@example.test',
    ];

    $this->actingAs($me)->patch('/me', $crafted)->assertSessionHasNoErrors();
    $me->refresh();
    expect($me->login)->toBe(LoginKind::User)->and($me->notes)->toBe('A made-up note')
        ->and($me->organisation_name)->toBeNull()->and($me->phone)->toBe('0400 999 000')
        ->and($me->first_name)->toBe('Made-up');

    // The first-log-in welcome too.
    $new = editSelf(attributes: ['email' => 'new@example.test', 'details_confirmed_at' => null]);
    $this->actingAs($new)->post('/me/confirm', ['email' => 'new@example.test'] + $crafted)->assertRedirect('/');
    $new->refresh();
    expect($new->login)->toBe(LoginKind::User)->and($new->notes)->toBe('A made-up note')
        ->and($new->details_confirmed_at)->not->toBeNull();
});

it('lets a carer change the name of the person they look after', function () {
    $carer = editSelf();
    $child = Contact::factory()->child($carer)->create(['first_name' => 'Little', 'last_name' => 'One']);

    $this->actingAs($carer)->patch("/me?person={$child->id}", [
        'first_name' => 'Lily', 'last_name' => 'One', 'login' => 'user', 'notes' => 'Changed',
        'phone' => '0400 000 001',
    ])->assertSessionHasNoErrors();

    $child->refresh();
    expect($child->first_name)->toBe('Lily')
        ->and($child->login)->toBe(LoginKind::None)->and($child->notes)->toBeNull()
        ->and($child->phone)->toBe('0400 000 001');
});

it('shows name as fields on My details and the welcome', function () {
    $me = editSelf();

    $this->actingAs($me)->get('/me')->assertOk()
        ->assertSee('name="first_name"', false)->assertSee('name="last_name"', false)->assertDontSee('name="birth_date"', false)
        ->assertDontSee('The Secretary keeps names');

    $new = editSelf(attributes: ['email' => 'new@example.test', 'details_confirmed_at' => null]);
    $this->actingAs($new)->get('/me')->assertOk()->assertSee('Welcome to the new BMS!')
        ->assertSee('name="first_name"', false)->assertDontSee('name="birth_date"', false)->assertSee('name="mobile"', false);
});

it('lets a former resident still change their own details', function () {
    Mail::fake();
    $former = editSelf('leaving-user');

    $this->actingAs($former)->patch('/me', ['phone' => '0400 222 333', 'mobile' => '0411', 'address' => '9 Elsewhere Road'])
        ->assertRedirect('/me')->assertSessionHasNoErrors();
    // Their log-in email too, with their password and a link to the new address (#155).
    $this->post('/me/email', ['email' => 'moved@example.test', 'current_password' => 'password'])->assertRedirect('/me')->assertSessionHasNoErrors();
    Mail::assertSent(ConfirmLoginEmail::class, function ($m) {
        $this->post(parse_url($m->url, PHP_URL_PATH))->assertRedirect('/me');

        return $m->hasTo('moved@example.test');
    });

    $former->refresh();
    expect($former->phone)->toBe('0400 222 333')->and($former->address)->toBe('9 Elsewhere Road')->and($former->email)->toBe('moved@example.test');
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('self@example.test'));
});

it('tells the old address when a log-in email changes', function () {
    Mail::fake();
    $me = editSelf();

    $this->actingAs($me)->post('/me/email', ['email' => 'other@example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
    Mail::assertSent(ConfirmLoginEmail::class, function ($m) {
        $this->post(parse_url($m->url, PHP_URL_PATH))->assertRedirect('/me');

        return $m->hasTo('other@example.test');
    });

    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('self@example.test') && $m->newEmail === 'other@example.test');
    expect(AuditEntry::where('action', 'email_change')->where('subject_id', $me->id)->count())->toBe(1);
});

it('lists the people a carer looks after, but not for a former resident', function () {
    $carer = editSelf();
    $child = Contact::factory()->child($carer)->create(['first_name' => 'Little', 'last_name' => 'One']);

    $this->actingAs($carer)->get('/me')->assertSee('People you look after')->assertSee("/me?person={$child->id}", false);

    $former = editSelf('leaving-user', ['email' => 'former@example.test']);
    Contact::factory()->child($former)->create(['first_name' => 'Hidden', 'last_name' => 'Child']);
    $this->actingAs($former)->get('/me')->assertOk()->assertDontSee('People you look after')->assertDontSee('Hidden Child');
});

it('has no change requests any more', function () {
    $secretary = editSelf('admin-team');

    $this->actingAs($secretary)->get('/register/corrections')->assertNotFound();
    $this->post('/me/correction', ['where_i_live' => 'Elsewhere'])->assertNotFound();
    $this->get('/me')->assertDontSee('/me/correction', false);
    $this->get('/register')->assertDontSee('corrections to check');
});

it('does not count a link whose carer is withdrawn as looking after someone', function () {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->inGroup('residents')->caredForBy($carer)->create(['details_confirmed_at' => null]);
    $lot = Lot::factory()->create();
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    Occupancy::factory()->create(['contact_id' => $child->id, 'household_id' => $household->id, 'role' => 'family', 'moved_in' => '2020-01-01']);
    $secretary = editSelf('admin-team');

    expect(WelcomeFirst::mustWelcome($child->id))->toBeFalse();
    $this->actingAs($secretary)->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->assertViewHas('lookedAfter', fn ($ids) => in_array($child->id, $ids, true));
    $before = $this->get('/register')->viewData('tiles')['unconfirmed'];

    $carer->withdraw('Added twice');

    expect(WelcomeFirst::mustWelcome($child->id))->toBeTrue()
        ->and($child->carers())->toBeEmpty();
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertViewHas('lookedAfter', fn ($ids) => ! in_array($child->id, $ids, true));
    expect($this->get('/register')->viewData('tiles')['unconfirmed'])->toBe($before + 1);
});

it('shows the auditor their own details read-only, with no save button and no welcome form', function () {
    $auditor = editSelf('auditors', ['details_confirmed_at' => null, 'phone' => '0400 777 888']);

    $this->actingAs($auditor)->get('/me')->assertOk()
        ->assertDontSee('Welcome to the new BMS!')->assertDontSee('All correct, save')
        ->assertSee('Made-up Neighbour')->assertSee('self@example.test')->assertSee('0400 777 888')
        ->assertSee('You can read your details but not change them.')->assertDontSee('auditor')
        ->assertDontSee('name="email"', false)->assertDontSee('name="phone"', false)->assertDontSee('name="groups[]"', false)
        ->assertDontSee('>Save<', false)->assertDontSee('Staying at another house');

    // The auditor reads and never changes, so the form would be refused anyway.
    $this->patch('/me', ['phone' => '1'])->assertForbidden();
    $this->post('/me/confirm', ['phone' => '1'])->assertForbidden();
    expect($auditor->fresh()->phone)->toBe('0400 777 888');
});

it('names the looked-after person, not "you", when a carer views their details', function () {
    $carer = editSelf();
    $child = Contact::factory()->child($carer)->create(['first_name' => 'Little', 'last_name' => 'One']);

    $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()
        ->assertSee('About Little One')->assertSee("Little's phone", false)->assertSee('Where Little One lives')
        ->assertDontSee('About you')->assertDontSee('your phone')->assertDontSee('Where you live')->assertDontSee("Groups you're part of", false);

    $this->get('/me')->assertOk()->assertSee('About you')->assertSee('your phone')->assertSee('Where you live');
});

it('says who sees the details, carers included, and names the person on the auditor\'s read-only page', function () {
    $carer = editSelf();
    $child = Contact::factory()->child($carer)->create(['first_name' => 'Little', 'last_name' => 'One']);

    $this->actingAs($carer)->get('/me')->assertOk()
        ->assertSee('Only you, the people who look after you and those who keep the contacts see your phone and email.')
        ->assertDontSee('Only those who keep the contacts');
    $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()
        ->assertSee("Only Little, the people who look after Little (you among them) and those who keep the contacts see Little's phone and email.", false);

    $auditor = editSelf('auditors', ['email' => 'auditor@example.test']);
    $ward = Contact::factory()->child($auditor)->create(['first_name' => 'Tiny', 'last_name' => 'Two']);
    $this->actingAs($auditor)->get("/me?person={$ward->id}")->assertOk()
        ->assertSee('About Tiny Two')->assertDontSee('About you');
    $this->actingAs($auditor)->get('/me')->assertOk()->assertSee('About you');
});

it('lets a person change their own address for service', function () {
    $me = editSelf();

    $this->actingAs($me)->patch('/me', ['address_for_service' => 'PO Box 7, Bellingen NSW 2454'])
        ->assertRedirect('/me')->assertSessionHasNoErrors();

    expect($me->fresh()->address_for_service)->toBe('PO Box 7, Bellingen NSW 2454');
    $this->get('/me')->assertOk()->assertSee('Address for service (optional)');
});

it('lets a carer join a group for the person they look after, and nobody else', function () {
    $carer = editSelf();
    $child = Contact::factory()->child($carer)->create(['first_name' => 'Little', 'last_name' => 'One']);
    $group = Group::factory()->create(['name' => 'Kids club']);

    $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()->assertSee('Groups Little One is part of')->assertSee('action="'.route('groups.join', $group->id, false).'"', false);
    $this->post(route('groups.join', $group->id, false), ['person' => $child->id])->assertRedirect()->assertSessionHasNoErrors();
    expect(GroupMembership::where('contact_id', $child->id)->where('state', 'current')->exists())->toBeTrue();

    $this->actingAs(editSelf(attributes: ['email' => 'stranger@example.test']))->post(route('groups.join', $group->id, false), ['person' => $child->id])->assertForbidden();
});

it('does not put an email on a log-in given while the save was under way (#440)', function (string $who) {
    $actor = $who === 'carer' ? editSelf() : Contact::factory()->inGroup('admin-team')->create();
    $person = Contact::factory()->withoutLogin()->caredForBy($actor)->create(['email' => 'teen@example.test']);

    // A system admin gives the log-in after the page's code has read the contact, just before it saves.
    $given = false;
    Event::listen('eloquent.retrieved: '.Contact::class, function (Contact $read) use ($person, &$given) {
        if (! $given && $read->is($person) && $read->login === LoginKind::None) {
            $given = true;
            DB::table('contacts')->where('id', $person->id)->update(['login' => LoginKind::User->value]);
        }
    });

    $this->actingAs($actor);
    $data = ['first_name' => 'Teen', 'last_name' => 'Ager', 'email' => 'attacker@example.test'];
    $this->patch($who === 'carer' ? "/me?person={$person->id}" : "/contacts/{$person->id}/edit", $data)
        ->assertSessionHasErrors(['email' => 'This contact was given a log-in just now, so the email was not changed. Open the page again.']);

    expect($given)->toBeTrue()
        ->and(DB::table('contacts')->where('id', $person->id)->value('login_email'))->toBe('teen@example.test');
})->with(['carer', 'officer']);
