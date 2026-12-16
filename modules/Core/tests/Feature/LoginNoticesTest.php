<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Modules\Core\Mail\PasswordWasSet;
use Modules\Core\Mail\RecoveryCodeUsed;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\TwoStep\RecoveryCodes;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

// What the log-in records and whom it tells (#161).

const NOTICES_PASSWORD = 'a-long-enough-pass';

function noticesResident(): Contact
{
    return Contact::factory()->inGroup('residents')->create(['password' => NOTICES_PASSWORD]);
}

function noticesTwoStep(Contact $c): TwoStepLogin
{
    return TwoStepLogin::forceCreate(['contact_id' => $c->id, 'secret' => (new Google2FA)->generateSecretKey(32), 'confirmed_at' => now()]);
}

/** @return list<string> */
function noticesActions(): array
{
    return AuditEntry::query()->orderBy('seq')->pluck('action')->all();
}

it('records a right password that waits for its two-step code', function () {
    $c = noticesResident();
    noticesTwoStep($c);

    $this->post('/login', ['email' => $c->email, 'password' => NOTICES_PASSWORD])->assertRedirect('/login/two-step');

    $this->assertGuest();
    $entry = AuditEntry::query()->where('action', 'password_accepted')->sole();
    expect($entry->text())->toContain('two-step code')
        ->and(noticesActions())->not->toContain('login');
});

it('does not record password_accepted for a log-in without two-step', function () {
    $c = noticesResident();

    $this->post('/login', ['email' => $c->email, 'password' => NOTICES_PASSWORD])->assertRedirect();

    expect(noticesActions())->toContain('login')->not->toContain('password_accepted');
});

it('mails the owner when a password is set from a link', function () {
    Mail::fake();
    $c = noticesResident();
    $token = Password::createToken($c);
    $new = 'brand-new-password-1';

    $this->post('/password/set', ['token' => $token, 'email' => $c->email, 'password' => $new, 'password_confirmation' => $new])
        ->assertRedirect('/login');

    Mail::assertSent(PasswordWasSet::class, fn ($m) => $m->hasTo($c->email));
    Mail::assertSent(PasswordWasSet::class, 1);
});

it('mails nobody when a password link is refused', function () {
    Mail::fake();
    $c = noticesResident();

    $this->post('/password/set', ['token' => 'not-a-token', 'email' => $c->email, 'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1'])
        ->assertSessionHasErrors('email');
    $this->post('/password/set', ['token' => 'not-a-token', 'email' => 'nobody@example.test', 'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1'])
        ->assertSessionHasErrors('email');

    Mail::assertNothingSent();
});

it('mails the owner when a recovery code is used to log in, with the codes left', function () {
    Mail::fake();
    $c = noticesResident();
    $login = noticesTwoStep($c);
    $rc = app(RecoveryCodes::class);
    $codes = $rc->generate();
    $rc->store($login, $codes);

    $this->post('/login', ['email' => $c->email, 'password' => NOTICES_PASSWORD]);
    $this->post('/login/two-step', ['recovery' => $codes[0]])->assertRedirect('/');

    $this->assertAuthenticatedAs($c);
    Mail::assertSent(RecoveryCodeUsed::class, fn ($m) => $m->hasTo($c->email) && $m->left === count($codes) - 1);
    Mail::assertSent(RecoveryCodeUsed::class, 1);
});

it('mails nobody for a wrong recovery code', function () {
    Mail::fake();
    $c = noticesResident();
    $login = noticesTwoStep($c);
    $rc = app(RecoveryCodes::class);
    $rc->store($login, $rc->generate());

    $this->post('/login', ['email' => $c->email, 'password' => NOTICES_PASSWORD]);
    $this->post('/login/two-step', ['recovery' => 'aaaaa-aaaaa'])->assertSessionHasErrors('recovery');

    Mail::assertNotSent(RecoveryCodeUsed::class);
});

it('still logs in when the recovery-code notice cannot be sent', function () {
    $c = noticesResident();
    $login = noticesTwoStep($c);
    $rc = app(RecoveryCodes::class);
    $codes = $rc->generate();
    $rc->store($login, $codes);
    Mail::shouldReceive('to')->andThrow(new RuntimeException('mail server down'));

    $this->post('/login', ['email' => $c->email, 'password' => NOTICES_PASSWORD]);
    $this->post('/login/two-step', ['recovery' => $codes[0]])->assertRedirect('/');

    $this->assertAuthenticatedAs($c);
});
