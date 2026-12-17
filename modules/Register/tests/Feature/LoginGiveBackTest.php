<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Modules\Core\Access\LoginKind;
use Modules\Core\Mail\ConfirmAdminLoginEmail;
use Modules\Core\Mail\Invitation;
use Modules\Core\Models\Contact;

// A log-in is given back only at the address its owner last proved they read (#319), so a system admin
// cannot end someone's log-in, change the email and give the log-in back to an address the admin reads.

/** A person who set their password from a mailed link, so their address is confirmed. */
function gbPerson(): Contact
{
    $person = Contact::factory()->inGroup('residents')->create(['email' => 'theirs@example.test']);
    $token = Password::broker()->createToken($person);
    test()->post('/password/set', ['token' => $token, 'email' => 'theirs@example.test', 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertSessionHasNoErrors()->assertRedirect('/login');

    return $person->fresh();
}

it('keeps the address a password was set from as the confirmed one', function () {
    Mail::fake();
    $person = gbPerson();

    expect($person->confirmed_email)->toBe('theirs@example.test')->and($person->password_set_at)->not->toBeNull();
});

it('keeps the address a move was confirmed at as the confirmed one', function () {
    Mail::fake();
    $person = gbPerson();
    $admin = Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin)->patch("/contacts/{$person->id}/edit", [
        'first_name' => $person->first_name, 'last_name' => $person->last_name, 'email' => 'moved@example.test', 'email_reason' => 'New address',
    ])->assertSessionHasNoErrors();
    $url = Mail::sent(ConfirmAdminLoginEmail::class)->first()->url;
    auth()->logout();
    test()->flushSession();
    // Asking moves nothing, and confirms nothing.
    expect($person->fresh()->confirmed_email)->toBe('theirs@example.test');

    $this->post(parse_url($url, PHP_URL_PATH), ['current_password' => 'a-long-enough-pass'])->assertSessionHasNoErrors();

    expect($person->fresh()->email)->toBe('moved@example.test')->and($person->fresh()->confirmed_email)->toBe('moved@example.test');
});

it('refuses to give a log-in back at an address its owner never confirmed', function () {
    Mail::fake();
    $person = gbPerson();
    $admin = Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin);

    // End the log-in, then change the email while there is none.
    $this->post("/contacts/{$person->id}/login", ['login' => 'none'])->assertSessionHasNoErrors();
    $this->patch("/contacts/{$person->id}/edit", ['first_name' => $person->first_name, 'last_name' => $person->last_name, 'email' => 'admins@example.test'])
        ->assertSessionHasNoErrors();
    expect($person->fresh()->email)->toBe('admins@example.test');

    $this->post("/contacts/{$person->id}/login", ['login' => 'user'])
        ->assertSessionHasErrors(['login' => 'They last used their log-in at theirs@example.test. Give the log-in back at that address; once they are in, they can move it to a new one.']);
    expect($person->fresh()->login)->toBe(LoginKind::None);
    Mail::assertNotSent(Invitation::class);

    // The htmx panel says the same.
    $this->post("/contacts/{$person->id}/login", ['login' => 'user'], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('They last used their log-in at theirs@example.test.');

    // Back at the confirmed address, it is given.
    $this->patch("/contacts/{$person->id}/edit", ['first_name' => $person->first_name, 'last_name' => $person->last_name, 'email' => 'Theirs@Example.test'])
        ->assertSessionHasNoErrors();
    $this->post("/contacts/{$person->id}/login", ['login' => 'user'])->assertSessionHasNoErrors();
    expect($person->fresh()->login)->toBe(LoginKind::User);
    Mail::assertSent(Invitation::class, fn ($m) => $m->hasTo('theirs@example.test'));
});

it('gives a log-in at any address to someone who never confirmed one', function () {
    Mail::fake();
    $person = Contact::factory()->withoutLogin()->create(['email' => 'first@example.test']);
    $this->actingAs(Contact::factory()->systemAdmin()->create());

    $this->post("/contacts/{$person->id}/login", ['login' => 'user'])->assertSessionHasNoErrors();

    expect($person->fresh()->login)->toBe(LoginKind::User)->and($person->fresh()->confirmed_email)->toBeNull();
});
