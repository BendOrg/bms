<?php

use Illuminate\Support\Facades\Mail;
use Modules\Core\Http\Middleware\RequireTwoStep;
use Modules\Core\Mail\ConfirmLoginEmail;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use PragmaRX\Google2FA\Google2FA;

const EMAIL_CHANGE_SECRET = 'JBSWY3DPEHPK3PXP';

function lecEmailChanger(array $attributes = []): Contact
{
    return Contact::factory()->inGroup('residents')->create($attributes + ['email' => 'mine@example.test', 'details_confirmed_at' => now()]);
}

/** Asks for the change and returns the link's token from the mail. */
function lecAskEmailChange($test, Contact $me, string $new = 'moved@example.test'): string
{
    $test->actingAs($me)->post('/me/email', ['email' => $new, 'current_password' => 'password'])
        ->assertRedirect('/me')->assertSessionHasNoErrors();
    $token = null;
    Mail::assertSent(ConfirmLoginEmail::class, function (ConfirmLoginEmail $m) use ($new, &$token) {
        $token = substr($m->url, strrpos($m->url, '/') + 1);

        return $m->hasTo($new);
    });

    return (string) $token;
}

it('does not move the log-in email from My details', function () {
    Mail::fake();
    $me = lecEmailChanger();

    $this->actingAs($me)->patch('/me', ['email' => 'taken-over@example.test', 'phone' => '0400 000 111'])->assertSessionHasErrors('email');

    expect($me->fresh()->email)->toBe('mine@example.test')->and($me->fresh()->phone)->toBeNull();
    Mail::assertNothingSent();
    $this->get('/me')->assertSee('/me/email', false)->assertDontSee('name="email"', false);
});

it('asks for the current password before sending a link', function () {
    Mail::fake();
    $me = lecEmailChanger();

    $this->actingAs($me)->post('/me/email', ['email' => 'thief@example.test'])->assertSessionHasErrors('current_password');
    $this->post('/me/email', ['email' => 'thief@example.test', 'current_password' => 'wrong-password'])->assertSessionHasErrors('current_password');

    Mail::assertNothingSent();
    expect($me->fresh()->email)->toBe('mine@example.test')
        ->and(AuditEntry::where('action', 'reauth_failed')->where('subject_id', $me->id)->count())->toBe(1);
});

it('moves the log-in only once the new address opens its link, and tells the old one', function () {
    Mail::fake();
    $me = lecEmailChanger();
    $token = lecAskEmailChange($this, $me);

    expect($me->fresh()->email)->toBe('mine@example.test');
    Mail::assertNotSent(LoginEmailChanged::class);
    expect(AuditEntry::where('action', 'email_change_asked')->where('subject_id', $me->id)->count())->toBe(1);

    $this->get("/me/email/{$token}")->assertOk()->assertSee('moved@example.test');
    expect($me->fresh()->email)->toBe('mine@example.test');

    $this->post("/me/email/{$token}")->assertRedirect('/me');
    // The new address opened its link, so a log-in may be given back there (#319).
    expect($me->fresh()->email)->toBe('moved@example.test')->and($me->fresh()->confirmed_email)->toBe('moved@example.test');
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('mine@example.test') && $m->newEmail === 'moved@example.test');

    // The link works once.
    $this->post("/me/email/{$token}")->assertRedirect('/me/email')->assertSessionHasErrors('email');
});

it('takes no link of someone else, an old link, or one past its hours', function () {
    Mail::fake();
    $me = lecEmailChanger();
    $other = lecEmailChanger(['email' => 'other@example.test']);

    $first = lecAskEmailChange($this, $me, 'first@example.test');
    $second = lecAskEmailChange($this, $me, 'second@example.test');

    $this->actingAs($other)->post("/me/email/{$second}")->assertRedirect('/me/email');
    $this->actingAs($me)->post("/me/email/{$first}")->assertRedirect('/me/email');
    expect($me->fresh()->email)->toBe('mine@example.test');

    $this->travel(config('bms.email_change_link_hours') + 1)->hours();
    $this->actingAs($me)->post("/me/email/{$second}")->assertRedirect('/me/email');
    expect($me->fresh()->email)->toBe('mine@example.test');
});

it('asks for the two-step code as well when the person has one', function () {
    Mail::fake();
    $me = lecEmailChanger();
    TwoStepLogin::forceCreate(['contact_id' => $me->id, 'secret' => EMAIL_CHANGE_SECRET, 'confirmed_at' => now()]);

    $this->actingAs($me)->withSession([RequireTwoStep::VERIFIED => TwoStepLogin::currentFor($me)->id])
        ->post('/me/email', ['email' => 'moved@example.test', 'current_password' => 'password'])->assertSessionHasErrors('current_code');
    $this->post('/me/email', ['email' => 'moved@example.test', 'current_password' => 'password', 'current_code' => '000000'])->assertSessionHasErrors('current_password');
    Mail::assertNothingSent();

    $otp = (new Google2FA)->getCurrentOtp(EMAIL_CHANGE_SECRET);
    $this->post('/me/email', ['email' => 'moved@example.test', 'current_password' => 'password', 'current_code' => $otp])->assertSessionHasNoErrors();
    Mail::assertSent(ConfirmLoginEmail::class, fn ($m) => $m->hasTo('moved@example.test'));
});

it('pauses after too many wrong passwords', function () {
    Mail::fake();
    $me = lecEmailChanger();
    $max = config('bms.login_max_attempts');

    foreach (range(1, $max) as $i) {
        $this->actingAs($me)->post('/me/email', ['email' => 'x@example.test', 'current_password' => "wrong-{$i}"]);
    }
    $this->post('/me/email', ['email' => 'x@example.test', 'current_password' => 'password'])
        ->assertSessionHasErrors(['current_password' => 'Too many wrong tries. Please wait '.config('bms.login_lockout_minutes').' minutes and try again.']);
    Mail::assertNothingSent();
});

it('refuses an address another log-in uses', function () {
    Mail::fake();
    lecEmailChanger(['email' => 'taken@example.test']);
    $me = lecEmailChanger();

    $this->actingAs($me)->post('/me/email', ['email' => 'taken@example.test', 'current_password' => 'password'])->assertSessionHasErrors('email');
    Mail::assertNothingSent();
});

it('lets nobody without edit-my-details change their log-in email', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();

    $this->actingAs($auditor)->get('/me/email')->assertForbidden();
    $this->post('/me/email', ['email' => 'a@example.test', 'current_password' => 'password'])->assertForbidden();
});

it('asks for the current password before two-step log-in is first set up', function () {
    Mail::fake();
    $me = lecEmailChanger();
    $otp = (new Google2FA)->getCurrentOtp(EMAIL_CHANGE_SECRET);

    $this->actingAs($me)->withSession(['two_step.new_secret' => EMAIL_CHANGE_SECRET])
        ->post('/me/two-step', ['code' => $otp])->assertSessionHasErrors('current_password');
    expect(TwoStepLogin::count())->toBe(0);

    $this->post('/me/two-step', ['code' => $otp, 'current_password' => 'password'])->assertRedirect('/me/two-step/codes');
    expect(TwoStepLogin::count())->toBe(1);
});
