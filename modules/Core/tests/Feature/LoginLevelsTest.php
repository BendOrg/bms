<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

function levelsPassword(): string
{
    return 'a-long-enough-pass';
}

it('starts a new contact with no log-in', function () {
    expect((new Contact)->access_level)->toBe(AccessLevel::None)
        ->and((new Contact)->hasLogin())->toBeFalse()
        ->and(Contact::factory()->make()->hasLogin())->toBeTrue();
});

it('names the two new levels in plain words', function () {
    expect(AccessLevel::None->label())->toBe('No log-in')
        ->and(AccessLevel::FormerResident->label())->toBe('Former resident')
        ->and(AccessLevel::FormerResident->value)->toBe('former_resident')
        ->and(AccessLevel::logins())->toContain(AccessLevel::FormerResident)->not->toContain(AccessLevel::None)
        ->and(AccessLevel::invitable())->not->toContain(AccessLevel::FormerResident)->not->toContain(AccessLevel::None);
});

it('refuses to sign in a contact with level None', function () {
    // A demoted contact may still hold a password from before.
    $contact = Contact::factory()->withoutLogin()->create(['email' => 'none@example.test', 'password' => levelsPassword()]);

    $this->post('/login', ['email' => 'none@example.test', 'password' => levelsPassword()])
        ->assertSessionHasErrors(['email' => 'The email or password is wrong, or this log-in is switched off.']);
    $this->assertGuest();

    // A wrong password gives the same message: the page never tells which emails BMS knows (#78).
    $this->post('/login', ['email' => 'none@example.test', 'password' => 'not-the-password'])
        ->assertSessionHasErrors(['email' => 'The email or password is wrong, or this log-in is switched off.']);
    $this->assertGuest();
    expect($contact->fresh()->hasLogin())->toBeFalse();
});

it('signs in the log-in when a contact without a log-in shares its email', function () {
    // The contact without a log-in comes first, so a plain lookup by email would find it.
    Contact::factory()->organisation('Made-up Trust')->create(['email' => 'jane@example.test', 'password' => null]);
    $jane = Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'jane@example.test', 'password' => levelsPassword()]);

    $this->post('/login', ['email' => 'Jane@Example.test', 'password' => levelsPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($jane);
});

it('sets the password of the log-in, not of a contact without one that shares the email', function () {
    $organisation = Contact::factory()->organisation('Made-up Trust')->create(['email' => 'jane@example.test', 'password' => null]);
    $jane = Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'jane@example.test', 'password_set_at' => null]);
    $token = Password::createToken($jane);

    $this->post('/password/set', ['token' => $token, 'email' => 'jane@example.test', 'password' => levelsPassword(), 'password_confirmation' => levelsPassword()])
        ->assertRedirect('/login');

    expect($jane->fresh()->password_set_at)->not->toBeNull()
        ->and($organisation->fresh()->password)->toBeNull();
});

it('logs out a signed-in contact whose level becomes None', function () {
    $contact = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $this->actingAs($contact)->get('/me')->assertOk();

    $contact->access_level = AccessLevel::None;
    $contact->save();

    $this->get('/me')->assertRedirect('/login')->assertSessionHasErrors(['email' => 'This contact has no log-in.']);
    $this->assertGuest();
});

it('keeps a former resident to their own pages', function (string $method, string $path, int $status) {
    RulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $former = Contact::factory()->level(AccessLevel::FormerResident)->create(['birth_date' => '1980-01-01']);

    $this->actingAs($former)->call($method, $path)->assertStatus($status);
})->with([
    'the register' => ['GET', '/register', 403],
    'task lists' => ['GET', '/work-hours/tasks', 403],
    'the job board' => ['GET', '/work-hours/board', 403],
    'recording time' => ['GET', '/work-hours/record', 403],
    'posting time' => ['POST', '/work-hours/record', 403],
    'a paper sheet' => ['GET', '/work-hours/paper/print', 403],
    'policy settings' => ['GET', '/settings', 403],
    'declaring a stay' => ['POST', '/me/stays', 403],
    'the contacts list' => ['GET', '/contacts', 403],
    'a contact page' => ['GET', '/contacts/1', 403],
    'the home page' => ['GET', '/', 200],
    'my details' => ['GET', '/me', 200],
    'my hours' => ['GET', '/work-hours', 200],
]);

it('lets a former resident log out', function () {
    $former = Contact::factory()->level(AccessLevel::FormerResident)->create();

    $this->actingAs($former)->post('/logout')->assertRedirect('/login');
    $this->assertGuest();
});

it('shows a former resident no links to pages they cannot reach', function () {
    RulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $former = Contact::factory()->level(AccessLevel::FormerResident)->create(['birth_date' => '1980-01-01']);

    $this->actingAs($former)->get('/work-hours')->assertOk()
        ->assertDontSee('href="/work-hours/record"', false)
        ->assertDontSee('href="/work-hours/tasks"', false)
        ->assertDontSee('href="/work-hours/board"', false);
});

it('refuses a second log-in with the same email', function () {
    Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'taken@example.test']);
    $other = Contact::factory()->withoutLogin()->create(['email' => 'TAKEN@example.test']);

    $v = Validator::make(['email' => 'Taken@Example.test', 'access_level' => 'neighbour'], ['email' => [new LoginEmailRule($other)]]);
    expect($v->fails())->toBeTrue()->and($v->errors()->first('email'))->toBe('Another log-in already uses this email.');

    $other->access_level = AccessLevel::Neighbour;
    expect(fn () => $other->save())->toThrow(UniqueConstraintViolationException::class);
    expect($other->fresh()->access_level)->toBe(AccessLevel::None);
});

it('lets a log-in keep its own email under the rule', function () {
    $own = Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'own@example.test']);

    $v = Validator::make(['email' => 'own@example.test'], ['email' => [new LoginEmailRule($own)]]);
    expect($v->passes())->toBeTrue();
});

it('refuses a log-in without an email, and a log-in for an organisation', function () {
    $v = Validator::make(['email' => '', 'access_level' => 'neighbour'], ['email' => ['nullable', new LoginEmailRule]]);
    expect($v->errors()->first('email'))->toBe('A log-in needs an email.');

    $organisation = Contact::factory()->organisation()->create(['email' => 'trust@example.test']);
    $v = Validator::make(['access_level' => 'neighbour'], ['access_level' => [new LoginEmailRule($organisation)]]);
    expect($v->errors()->first('access_level'))->toBe('An organisation contact cannot have a log-in.');

    $v = Validator::make(['email' => '', 'access_level' => 'none'], ['email' => ['nullable', new LoginEmailRule]]);
    expect($v->passes())->toBeTrue();
});

it('lets two contacts without log-ins share an email', function () {
    $a = Contact::factory()->withoutLogin()->create(['email' => 'shared@example.test']);
    $b = Contact::factory()->organisation()->create(['email' => 'shared@example.test']);
    $c = Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'shared@example.test']);

    expect(Contact::where('email', 'shared@example.test')->count())->toBe(3)
        ->and([$a->fresh()->login_email, $b->fresh()->login_email, $c->fresh()->login_email])->toBe([null, null, 'shared@example.test']);
});

it('clears the log-in when a contact is withdrawn', function () {
    $contact = Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'gone@example.test', 'active' => false]);

    $contact->withdraw('Added twice');

    $fresh = $contact->fresh();
    expect($fresh->access_level)->toBe(AccessLevel::None)
        ->and($fresh->withdrawn_at)->not->toBeNull()
        ->and($fresh->login_email)->toBeNull();
    $change = AuditEntry::where('action', 'level_change')->where('subject_id', $contact->id)->sole();
    expect($change->before_values)->toBe(['access_level' => 'neighbour'])->and($change->after_values)->toBe(['access_level' => 'none']);

    // The email no longer counts against another log-in's.
    Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'gone@example.test']);
    expect(Contact::where('email', 'gone@example.test')->count())->toBe(2);
});

it('gives a contact without a log-in no password link and does not switch it on or off', function () {
    Mail::fake();
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
    $none = Contact::factory()->withoutLogin()->create(['active' => false]);

    $this->post("/contacts/{$none->id}/password-link")->assertStatus(422);
    $this->patch("/contacts/{$none->id}/switch-on")->assertStatus(422);
    $this->patch("/contacts/{$none->id}/switch-off", ['reason' => 'Test'])->assertStatus(422);

    expect($none->fresh()->active)->toBeFalse();
    Mail::assertNothingSent();
});

it('tells the Treasurer an email in the bulk add belongs to a contact without a log-in', function () {
    Mail::fake();
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());
    Contact::factory()->withoutLogin()->create(['first_name' => 'Ann', 'last_name' => 'Lee', 'email' => 'ann@example.test']);
    Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'bob@example.test']);

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, ann@example.test, neighbour\nBob, Day, bob@example.test, neighbour"])
        ->assertSessionHasErrors('batch');

    $errors = session('errors')->get('batch');
    expect($errors[0])->toBe('Line 1: ann@example.test belongs to Ann Lee, who has no log-in: give them a level on their page instead.')
        ->and($errors[1])->toBe('Line 2: another log-in already uses bob@example.test.');
    Mail::assertNothingSent();
});

it('refuses a former resident level in the bulk add', function () {
    Mail::fake();
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());

    $this->post('/contacts/add-many', ['batch' => 'Ann, Lee, ann@example.test, former resident'])->assertSessionHasErrors('batch');
    expect(Contact::where('email', 'ann@example.test')->exists())->toBeFalse();
});

it('keeps a log-in email in lower case when the contact edit only changes its case', function () {
    Mail::fake();
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
    $login = Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'case@example.test', 'password_set_at' => now()]);

    $this->patch("/contacts/{$login->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'CASE@Example.test'])
        ->assertSessionHasNoErrors();

    expect($login->fresh()->email)->toBe('case@example.test')->and($login->fresh()->first_name)->toBe('A');
    expect(AuditEntry::where('action', 'email_change')->count())->toBe(0);
    Mail::assertNothingSent();
});

it('keeps the email of a contact without a log-in in lower case', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
    $none = Contact::factory()->withoutLogin()->create(['email' => 'none@example.test']);

    $this->patch("/contacts/{$none->id}/edit", ['first_name' => 'A', 'last_name' => 'B', 'email' => 'Other@Example.test'])
        ->assertSessionHasNoErrors();

    expect($none->fresh()->email)->toBe('other@example.test');
});

it('lets the Secretary add a contact whose email another contact already uses', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
    Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'jane@example.test']);

    $this->post('/contacts', ['first_name' => 'Second', 'last_name' => 'Contact', 'email' => 'Jane@Example.test'])
        ->assertSessionHasNoErrors();

    $added = Contact::where('last_name', 'Contact')->sole();
    expect($added->email)->toBe('jane@example.test')->and($added->hasLogin())->toBeFalse();
});

it('shows a former resident no groups and ignores groups they send', function () {
    $former = Contact::factory()->level(AccessLevel::FormerResident)->create();
    $kept = Group::factory()->create(['name' => 'Made-up kept group']);
    $other = Group::factory()->create(['name' => 'Made-up other group']);
    $membership = GroupMembership::create(['contact_id' => $former->id, 'group_id' => $kept->id]);

    $this->actingAs($former)->get('/me')->assertOk()
        ->assertDontSee("Groups you're part of")->assertDontSee('name="groups_sent"', false)
        ->assertDontSee('Made-up other group');

    $form = ['first_name' => $former->first_name, 'last_name' => $former->last_name, 'email' => $former->email, 'phone' => '0400 000 999'];
    $this->patch('/me', $form + ['groups_sent' => '1', 'groups' => [$other->id]])->assertSessionHasNoErrors();
    $this->post('/me/confirm', $form + ['groups_sent' => '1'])->assertSessionHasNoErrors();

    expect($former->fresh()->phone)->toBe('0400 000 999')
        ->and($membership->fresh()->withdrawn_at)->toBeNull()
        ->and(GroupMembership::where('contact_id', $former->id)->where('group_id', $other->id)->exists())->toBeFalse();
});

it('keeps a former resident to their own details, not those of someone they looked after', function () {
    $former = Contact::factory()->level(AccessLevel::FormerResident)->create();
    $child = Contact::factory()->child($former)->create(['phone' => '0400 000 111']);

    $this->actingAs($former)->get("/me?person={$child->id}")->assertForbidden();
    $this->patch("/me?person={$child->id}", ['first_name' => 'X', 'last_name' => 'Y', 'phone' => '0400 000 222'])->assertForbidden();

    expect($child->fresh()->phone)->toBe('0400 000 111')->and($child->fresh()->first_name)->not->toBe('X');
    $this->get("/me?person={$former->id}")->assertOk();
});

it('refuses to give a withdrawn contact a log-in level', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create());
    $gone = Contact::factory()->withoutLogin()->create(['email' => 'gone@example.test']);
    $gone->withdraw('Added twice');

    $this->patch("/contacts/{$gone->id}/level", ['access_level' => 'neighbour'])->assertStatus(422);

    expect($gone->fresh()->access_level)->toBe(AccessLevel::None);
});
