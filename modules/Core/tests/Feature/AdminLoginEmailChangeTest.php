<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Mail\ConfirmAdminLoginEmail;
use Modules\Core\Mail\ConfirmLoginEmail;
use Modules\Core\Mail\LoginEmailChangeAsked;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use PragmaRX\Google2FA\Google2FA;

// A system admin asks to move someone's log-in email; it moves once the person confirms it at the new
// address with their password, and their two-step code if they use one (#316).

const ADMIN_EMAIL_CHANGE_SECRET = 'JBSWY3DPEHPK3PXP';

function aecPerson(array $attributes = []): Contact
{
    return Contact::factory()->inGroup('residents')->create($attributes + ['email' => 'theirs@example.test', 'password_set_at' => now()]);
}

/** A system admin asks for the move on the contact page; returns the link's token from the mail. */
function aecAsk($test, Contact $person, string $new = 'new@example.test', string $reason = 'Asked at the office', ?Contact $admin = null): string
{
    $admin ??= Contact::factory()->systemAdmin()->create();
    $test->actingAs($admin)->patch("/contacts/{$person->id}/edit", [
        'first_name' => $person->first_name, 'last_name' => $person->last_name, 'email' => $new, 'email_reason' => $reason,
    ])->assertSessionHasNoErrors()->assertRedirect("/contacts/{$person->id}");
    $token = null;
    Mail::assertSent(ConfirmAdminLoginEmail::class, function (ConfirmAdminLoginEmail $m) use ($new, &$token) {
        if (! $m->hasTo(strtolower($new))) {
            return false;
        }
        $token = substr($m->url, strrpos($m->url, '/') + 1);

        return true;
    });
    // The link is opened by someone not logged in.
    auth()->logout();
    test()->flushSession();

    return (string) $token;
}

it('changes nothing on the request, and mails the link and a notice with the reason', function () {
    Mail::fake();
    $person = aecPerson();
    $admin = Contact::factory()->systemAdmin()->create();
    $token = aecAsk($this, $person, 'New@Example.test', 'Asked at the {ip} office', $admin);

    expect($person->fresh()->email)->toBe('theirs@example.test')->and($person->fresh()->login_email)->toBe('theirs@example.test')
        ->and(AuditEntry::where('action', 'email_change')->count())->toBe(0);

    // The request is audited, with the reason as the person's own text.
    $entry = AuditEntry::where('action', 'email_change_asked')->where('subject_id', $person->id)->sole();
    expect($entry->user_id)->toBe($admin->id)
        ->and($entry->after_values['reason'])->toBe('{reason}')
        ->and(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'reason')->value('value'))->toBe('Asked at the (ip) office')
        ->and(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'reason')->value('contact_id'))->toBe($person->id);

    Mail::assertSent(ConfirmAdminLoginEmail::class, fn ($m) => $m->hasTo('new@example.test') && ! $m->hasTo('theirs@example.test')
        && str_contains($m->render(), 'The reason they gave: Asked at the {ip} office'));
    Mail::assertSent(LoginEmailChangeAsked::class, fn ($m) => $m->hasTo('theirs@example.test') && $m->newEmail === 'new@example.test'
        && str_contains($m->render(), 'The reason they gave: Asked at the {ip} office'));
    Mail::assertSent(ConfirmAdminLoginEmail::class, 1);
    Mail::assertSent(LoginEmailChangeAsked::class, 1);
    Mail::assertNotSent(LoginEmailChanged::class);
    expect(strlen($token))->toBe(64);

    // The old email still logs in; the new one does not yet.
    $this->post('/login', ['email' => 'new@example.test', 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->post('/login', ['email' => 'theirs@example.test', 'password' => 'password'])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($person);
});

it('opens the link without a log-in, and moves the email once the password is right', function () {
    Mail::fake();
    $person = aecPerson();
    DB::table('sessions')->insert(['id' => 'made-up-session', 'user_id' => $person->id, 'ip_address' => '10.0.0.1', 'payload' => '', 'last_activity' => time()]);
    $token = aecAsk($this, $person);

    $this->assertGuest();
    $this->get("/login-email/{$token}")->assertOk()->assertSee('new@example.test')->assertSee('name="current_password"', false)
        ->assertDontSee('name="current_code"', false);
    expect($person->fresh()->email)->toBe('theirs@example.test');

    $this->post("/login-email/{$token}", ['current_password' => 'password'])->assertSessionHasNoErrors()->assertRedirect('/login');

    expect($person->fresh()->email)->toBe('new@example.test')->and($person->fresh()->login_email)->toBe('new@example.test');
    $entry = AuditEntry::where('action', 'email_change')->where('subject_id', $person->id)->sole();
    expect($entry->after_values['reason'])->toBe('{reason}')
        ->and(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'reason')->value('value'))->toBe('Asked at the office');
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('theirs@example.test') && $m->newEmail === 'new@example.test'
        && str_contains($m->render(), 'The reason they gave: Asked at the office'));
    Mail::assertSent(LoginEmailChanged::class, 1);
    expect(DB::table('sessions')->where('user_id', $person->id)->count())->toBe(0);

    // The new email logs in now, and the old one does not.
    $this->post('/login', ['email' => 'theirs@example.test', 'password' => 'password'])->assertSessionHasErrors('email');
    $this->post('/login', ['email' => 'new@example.test', 'password' => 'password'])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($person);
});

it('works once', function () {
    Mail::fake();
    $person = aecPerson();
    $token = aecAsk($this, $person);

    $this->post("/login-email/{$token}", ['current_password' => 'password'])->assertRedirect('/login');
    expect($person->fresh()->email)->toBe('new@example.test');

    $this->get("/login-email/{$token}")->assertOk()->assertSee('This link does not work any more')->assertDontSee('name="current_password"', false);
    $this->post("/login-email/{$token}", ['current_password' => 'password'])->assertSessionHasErrors('current_password');
    expect(AuditEntry::where('action', 'email_change')->count())->toBe(1);
    Mail::assertSent(LoginEmailChanged::class, 1);
});

it('stops working after its hours', function () {
    Mail::fake();
    $person = aecPerson();
    $token = aecAsk($this, $person);

    $this->travel(config('bms.email_change_link_hours') + 1)->hours();
    $this->get("/login-email/{$token}")->assertOk()->assertSee('This link does not work any more');
    $this->post("/login-email/{$token}", ['current_password' => 'password'])->assertSessionHasErrors('current_password');
    expect($person->fresh()->email)->toBe('theirs@example.test');
});

it('refuses a wrong password', function () {
    Mail::fake();
    $person = aecPerson();
    $token = aecAsk($this, $person);

    $this->post("/login-email/{$token}", [])->assertSessionHasErrors('current_password');
    $this->post("/login-email/{$token}", ['current_password' => 'wrong-password'])->assertSessionHasErrors('current_password');

    expect($person->fresh()->email)->toBe('theirs@example.test')
        ->and(AuditEntry::where('action', 'reauth_failed')->where('subject_id', $person->id)->count())->toBe(1);
    Mail::assertNotSent(LoginEmailChanged::class);

    // The link still works for the right password.
    $this->post("/login-email/{$token}", ['current_password' => 'password'])->assertSessionHasNoErrors();
    expect($person->fresh()->email)->toBe('new@example.test');
});

it('asks for the two-step code as well when the person has one, and refuses a missing or wrong one', function () {
    Mail::fake();
    $person = aecPerson();
    TwoStepLogin::forceCreate(['contact_id' => $person->id, 'secret' => ADMIN_EMAIL_CHANGE_SECRET, 'confirmed_at' => now()]);
    $token = aecAsk($this, $person);

    $this->get("/login-email/{$token}")->assertOk()->assertSee('name="current_code"', false);
    $this->post("/login-email/{$token}", ['current_password' => 'password'])->assertSessionHasErrors('current_code');
    $this->post("/login-email/{$token}", ['current_password' => 'password', 'current_code' => '000000'])->assertSessionHasErrors('current_password');
    expect($person->fresh()->email)->toBe('theirs@example.test');

    $otp = (new Google2FA)->getCurrentOtp(ADMIN_EMAIL_CHANGE_SECRET);
    $this->post("/login-email/{$token}", ['current_password' => 'password', 'current_code' => $otp])->assertSessionHasNoErrors();
    expect($person->fresh()->email)->toBe('new@example.test');
});

it('pauses after too many wrong passwords, as at log-in', function () {
    Mail::fake();
    $person = aecPerson();
    $token = aecAsk($this, $person);
    $max = config('bms.login_max_attempts');

    foreach (range(1, $max) as $i) {
        $this->post("/login-email/{$token}", ['current_password' => "wrong-{$i}"]);
    }
    $this->post("/login-email/{$token}", ['current_password' => 'password'])
        ->assertSessionHasErrors(['current_password' => 'Too many wrong tries. Please wait '.config('bms.login_lockout_minutes').' minutes and try again.']);
    expect($person->fresh()->email)->toBe('theirs@example.test');
});

it('lets a newer request replace an older one, and shows the system admin the one waiting', function () {
    Mail::fake();
    $person = aecPerson();
    $admin = Contact::factory()->systemAdmin()->create();
    $this->travelTo(now()->setDate(2027, 2, 3)->setTime(10, 0));
    $first = aecAsk($this, $person, 'first@example.test', 'First', $admin);
    $second = aecAsk($this, $person, 'second@example.test', 'Second', $admin);

    $this->actingAs($admin)->get("/contacts/{$person->id}")->assertOk()
        ->assertSee('second@example.test')->assertSee('3 Feb 2027')->assertDontSee('first@example.test');
    $this->get("/contacts/{$person->id}/edit")->assertOk()->assertSee('second@example.test');
    // Only a system admin sees it.
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get("/contacts/{$person->id}")->assertOk()
        ->assertDontSee('second@example.test');
    auth()->logout();
    $this->flushSession();

    $this->get("/login-email/{$first}")->assertSee('This link does not work any more');
    $this->post("/login-email/{$first}", ['current_password' => 'password'])->assertSessionHasErrors('current_password');
    expect($person->fresh()->email)->toBe('theirs@example.test');

    $this->post("/login-email/{$second}", ['current_password' => 'password'])->assertSessionHasNoErrors();
    expect($person->fresh()->email)->toBe('second@example.test');

    // Nothing waits any more.
    $this->actingAs($admin)->get("/contacts/{$person->id}")->assertOk()->assertDontSee('Waiting for them to confirm');
});

it('takes no link of an admin request on the My details page, nor a My details link here', function () {
    Mail::fake();
    $person = aecPerson(['details_confirmed_at' => now()]);
    $token = aecAsk($this, $person);

    // Logged in, the person cannot skip the password by using the My details confirmation.
    $this->actingAs($person)->post("/me/email/{$token}")->assertRedirect('/me/email');
    expect($person->fresh()->email)->toBe('theirs@example.test');

    // And a link the person asked for on My details does not open here.
    $this->post('/me/email', ['email' => 'self@example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
    $own = null;
    Mail::assertSent(ConfirmLoginEmail::class, function ($m) use (&$own) {
        $own = substr($m->url, strrpos($m->url, '/') + 1);

        return true;
    });
    auth()->logout();
    $this->flushSession();
    $this->get("/login-email/{$own}")->assertSee('This link does not work any more');
    $this->post("/login-email/{$own}", ['current_password' => 'password'])->assertSessionHasErrors('current_password');
    expect($person->fresh()->email)->toBe('theirs@example.test');
});

it('refuses the link while someone else is logged in, and logs the person out after their own confirmation', function () {
    Mail::fake();
    $person = aecPerson();
    $token = aecAsk($this, $person);
    $someoneElse = Contact::factory()->inGroup('residents')->create();

    $this->actingAs($someoneElse)->get("/login-email/{$token}")->assertOk()
        ->assertSee('Someone else is logged in')->assertDontSee('name="current_password"', false);
    $this->post("/login-email/{$token}", ['current_password' => 'password'])->assertSessionHasErrors('current_password');
    expect($person->fresh()->email)->toBe('theirs@example.test');
    $this->assertAuthenticatedAs($someoneElse);

    // Logged in as themselves, they still type their password, and are logged out once it moves.
    $this->actingAs($person)->get("/login-email/{$token}")->assertOk()->assertSee('name="current_password"', false);
    $this->post("/login-email/{$token}", ['current_password' => 'password'])->assertSessionHasNoErrors()->assertRedirect('/login');
    expect($person->fresh()->email)->toBe('new@example.test');
    $this->assertGuest();
});

it('refuses the link once the log-in is switched off', function () {
    Mail::fake();
    $person = aecPerson();
    $token = aecAsk($this, $person);
    $person->active = false;
    $person->save();

    $this->get("/login-email/{$token}")->assertSee('This link does not work any more');
    $this->post("/login-email/{$token}", ['current_password' => 'password'])->assertSessionHasErrors('current_password');
    expect($person->fresh()->email)->toBe('theirs@example.test');
});
