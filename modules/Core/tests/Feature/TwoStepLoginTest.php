<?php

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Security\KnownBrowser;
use Modules\Core\Security\LoginThrottle;
use Modules\Core\TwoStep\RecoveryCodes;
use PragmaRX\Google2FA\Google2FA;

const TWO_STEP_LOGIN_PASSWORD = 'a-long-enough-pass';

function tslTwoStepResident(array $state = []): Contact
{
    return Contact::factory()->inGroup('residents')->create(['password' => TWO_STEP_LOGIN_PASSWORD] + $state);
}

/** Gives the contact a two-step log-in with a known secret, and returns the secret. */
function tslWithTwoStep(Contact $c): string
{
    $secret = (new Google2FA)->generateSecretKey(32);
    TwoStepLogin::forceCreate(['contact_id' => $c->id, 'secret' => $secret, 'confirmed_at' => now()]);

    return $secret;
}

function tslOtp(string $secret): string
{
    return (new Google2FA)->getCurrentOtp($secret);
}

/** A six-digit code that is right for no step near now. */
function tslWrongOtp(string $secret): string
{
    $g = new Google2FA;
    $step = intdiv(time(), 30);
    $near = [];
    foreach (range($step - 2, $step + 2) as $s) {
        $near[] = $g->oathTotp($secret, $s);
    }
    for ($i = 0; in_array(sprintf('%06d', $i), $near, true); $i++);

    return sprintf('%06d', $i);
}

function tslPasswordStep($test, Contact $c)
{
    return $test->post('/login', ['email' => $c->email, 'password' => TWO_STEP_LOGIN_PASSWORD]);
}

function tslLastLoginText(): string
{
    return AuditEntry::query()->where('action', 'login')->orderByDesc('seq')->first()->text();
}

it('logs in as today when the person has no two-step log-in', function () {
    $c = tslTwoStepResident();

    tslPasswordStep($this, $c)->assertRedirect('/');
    $this->assertAuthenticatedAs($c);
});

it('asks for the code after a right password and is not logged in yet', function () {
    $c = tslTwoStepResident();
    tslWithTwoStep($c);

    tslPasswordStep($this, $c)->assertRedirect('/login/two-step');
    $this->assertGuest();
    $this->get('/')->assertRedirect('/login');
    $this->get('/login/two-step')->assertOk()->assertSee('name="code"', false)->assertSee('Use a recovery code instead');
});

it('logs in with the right code and writes the login text', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);

    // The password step does not make the browser known; the finished log-in does (#320).
    tslPasswordStep($this, $c)->assertCookieMissing(KnownBrowser::COOKIE);
    $this->post('/login/two-step', ['code' => tslOtp($secret)])->assertRedirect('/')->assertCookie(KnownBrowser::COOKIE);

    $this->assertAuthenticatedAs($c);
    expect(tslLastLoginText())->toContain('with two-step log-in');
    expect(session('two_step.pending'))->toBeNull();
});

it('refuses a code used once already', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);
    $code = tslOtp($secret);

    tslPasswordStep($this, $c);
    $this->post('/login/two-step', ['code' => $code])->assertRedirect('/');
    $this->post('/logout');
    $this->assertGuest();

    tslPasswordStep($this, $c)->assertRedirect('/login/two-step');
    $this->post('/login/two-step', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('accepts a code typed with a space', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);
    $code = tslOtp($secret);

    tslPasswordStep($this, $c);
    $this->post('/login/two-step', ['code' => substr($code, 0, 3).' '.substr($code, 3)])->assertRedirect('/');
    $this->assertAuthenticatedAs($c);
});

it('logs in with a recovery code once', function () {
    $c = tslTwoStepResident();
    tslWithTwoStep($c);
    $rc = app(RecoveryCodes::class);
    $codes = $rc->generate();
    $rc->store(TwoStepLogin::currentFor($c), $codes);

    tslPasswordStep($this, $c);
    $this->get('/login/two-step?recovery=1')->assertOk()->assertSee('name="recovery"', false);
    $this->post('/login/two-step', ['recovery' => strtoupper($codes[0])])->assertRedirect('/');
    $this->assertAuthenticatedAs($c);
    expect(tslLastLoginText())->toContain('with a recovery code');

    $this->post('/logout');
    tslPasswordStep($this, $c);
    $this->post('/login/two-step', ['recovery' => $codes[0]])->assertSessionHasErrors('recovery');
    $this->assertGuest();
});

it('counts wrong codes like wrong passwords and pauses after five', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);
    $ip = '203.0.113.44';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    tslPasswordStep($this, $c)->assertRedirect('/login/two-step');
    for ($i = 0; $i < 5; $i++) {
        $this->post('/login/two-step', ['code' => tslWrongOtp($secret)])
            ->assertSessionHasErrors(['code' => 'That code is not right. Use the current code from your app, or a recovery code.']);
    }
    $this->post('/login/two-step', ['code' => tslOtp($secret)])
        ->assertSessionHasErrors(['code' => 'Too many wrong tries. Please wait 15 minutes and try again.']);
    $this->assertGuest();

    $failed = AuditEntry::query()->where('action', 'two_step_failed')->get();
    expect($failed)->toHaveCount(5)
        ->and($failed->first()->text())->toBe("Wrong two-step code for {$c->email}.");
    expect(AuditEntry::query()->where('action', 'login_paused')->count())->toBe(1);

    // Five more failures from the address (on other log-ins) block it: the five wrong codes counted.
    for ($i = 0; $i < 5; $i++) {
        $this->post('/login', ['email' => "nobody{$i}@example.test", 'password' => 'wrong-password']);
    }
    expect(IpBlock::query()->where('ip_address', $ip)->count())->toBe(1);
});

it('lets the right password after wrong ones not reset the count', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);

    foreach (range(1, 4) as $i) {
        $this->post('/login', ['email' => $c->email, 'password' => 'wrong-wrong-wrong']);
    }
    tslPasswordStep($this, $c)->assertRedirect('/login/two-step');
    $this->post('/login/two-step', ['code' => tslWrongOtp($secret)])->assertSessionHasErrors('code');

    $this->post('/login/two-step', ['code' => tslOtp($secret)])
        ->assertSessionHasErrors(['code' => 'Too many wrong tries. Please wait 15 minutes and try again.']);
    $this->assertGuest();
});

it('clears the count after a full log-in with the code', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);
    $g = new Google2FA;
    $step = intdiv(time(), 30);

    foreach (range(1, 4) as $i) {
        $this->post('/login', ['email' => $c->email, 'password' => 'wrong-wrong-wrong']);
    }
    tslPasswordStep($this, $c);
    $this->post('/login/two-step', ['code' => $g->oathTotp($secret, $step - 1)])->assertRedirect('/');
    $this->post('/logout');

    foreach (range(1, 4) as $i) {
        $this->post('/login', ['email' => $c->email, 'password' => 'wrong-wrong-wrong']);
    }
    tslPasswordStep($this, $c)->assertRedirect('/login/two-step');
    $this->post('/login/two-step', ['code' => $g->oathTotp($secret, $step)])->assertRedirect('/');
    $this->assertAuthenticatedAs($c);
});

it('sends a stale pending step back to the password', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);

    tslPasswordStep($this, $c);
    $this->travel(6)->minutes();

    $this->post('/login/two-step', ['code' => tslOtp($secret)])->assertRedirect('/login');
    $this->assertGuest();
    expect(session('two_step.pending'))->toBeNull();
    $this->get('/login/two-step')->assertRedirect('/login');
});

it('sends someone without a pending step to the log-in page', function () {
    $this->get('/login/two-step')->assertRedirect('/login')->assertSessionHas('status', 'Please log in again.');
    $this->post('/login/two-step', ['code' => '123456'])->assertRedirect('/login');
    $this->assertGuest();
    expect(AuditEntry::query()->where('action', 'two_step_failed')->count())->toBe(0);
});

it('refuses the code when the log-in was switched off meanwhile', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);

    tslPasswordStep($this, $c);
    $c->active = false;
    $c->save();

    $this->post('/login/two-step', ['code' => tslOtp($secret)])->assertRedirect('/login')
        ->assertSessionHasErrors(['email' => 'The email or password is wrong, or this log-in is switched off.']);
    $this->assertGuest();
    expect(session('two_step.pending'))->toBeNull();
});

it('still asks for the code after a forgot-password reset', function () {
    $c = tslTwoStepResident();
    tslWithTwoStep($c);
    $token = Password::createToken($c);
    $new = 'brand-new-password-1';

    $this->post('/password/set', ['token' => $token, 'email' => $c->email, 'password' => $new, 'password_confirmation' => $new])
        ->assertRedirect('/login');
    $this->post('/login', ['email' => $c->email, 'password' => $new])->assertRedirect('/login/two-step');
    $this->assertGuest();
});

it('sends someone back to the page they asked for, but never to a partial', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);
    $g = new Google2FA;
    $step = intdiv(time(), 30);
    Route::middleware(['web', 'auth'])->get('/_t/two-step-page', fn () => 'ok');
    Route::middleware(['web', 'auth'])->get('/partials/two-step-fragment', fn () => 'fragment');

    $this->get('/_t/two-step-page')->assertRedirect('/login');
    tslPasswordStep($this, $c);
    $this->post('/login/two-step', ['code' => $g->oathTotp($secret, $step - 1)])->assertRedirect('/_t/two-step-page');
    $this->post('/logout');

    $this->get('/partials/two-step-fragment')->assertRedirect('/login');
    tslPasswordStep($this, $c);
    $this->post('/login/two-step', ['code' => $g->oathTotp($secret, $step)])->assertRedirect('/');
});

it('lets a leaving user log in with two-step log-in', function () {
    $c = Contact::factory()->leavingUser()->create(['password' => TWO_STEP_LOGIN_PASSWORD]);
    $secret = tslWithTwoStep($c);

    tslPasswordStep($this, $c)->assertRedirect('/login/two-step');
    $this->get('/login/two-step')->assertOk();
    $this->post('/login/two-step', ['code' => tslOtp($secret)])->assertRedirect('/');
    $this->assertAuthenticatedAs($c);
});

it('counts a try before the secret is checked, so tries at once cannot pass the limit', function () {
    $throttle = fn () => LoginThrottle::logIn('someone@example.test', '203.0.113.50');

    // Five tries begin together and none has failed yet: the sixth is refused all the same.
    foreach (range(1, 5) as $i) {
        expect($throttle()->attempt())->toBeNull();
    }
    expect($throttle()->attempt())->toBe('Too many wrong tries. Please wait 15 minutes and try again.');
});

it('limits wrong codes per person, whatever address they come from', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);

    foreach (range(1, 5) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"]);
        tslPasswordStep($this, $c)->assertRedirect('/login/two-step');
        $this->post('/login/two-step', ['code' => tslWrongOtp($secret)])
            ->assertSessionHasErrors(['code' => 'That code is not right. Use the current code from your app, or a recovery code.']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.6']);
    tslPasswordStep($this, $c)->assertRedirect('/login/two-step');
    $this->post('/login/two-step', ['code' => tslOtp($secret)])
        ->assertSessionHasErrors(['code' => 'Too many wrong tries. Please wait 15 minutes and try again.']);
    $this->assertGuest();
});

it('counts and audits a wrong recovery code towards the same limit', function () {
    $c = tslTwoStepResident();
    tslWithTwoStep($c);
    $rc = app(RecoveryCodes::class);
    $codes = $rc->generate();
    $rc->store(TwoStepLogin::currentFor($c), $codes);

    foreach (range(1, 5) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"]);
        tslPasswordStep($this, $c);
        $this->post('/login/two-step', ['recovery' => 'aaaaa-aaaaa'])->assertSessionHasErrors('recovery');
    }
    expect(AuditEntry::query()->where('action', 'two_step_failed')->count())->toBe(5);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.6']);
    tslPasswordStep($this, $c);
    $this->post('/login/two-step', ['recovery' => $codes[0]])
        ->assertSessionHasErrors(['recovery' => 'Too many wrong tries. Please wait 15 minutes and try again.']);
    $this->assertGuest();
    expect(TwoStepLogin::currentFor($c)->codesLeft())->toBe(10);
});

it('refuses a pending step used from another address', function () {
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10']);
    tslPasswordStep($this, $c)->assertRedirect('/login/two-step');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11']);
    $this->post('/login/two-step', ['code' => tslOtp($secret)])
        ->assertRedirect('/login')->assertSessionHas('status', 'Please log in again.');
    $this->assertGuest();
    expect(session('two_step.pending'))->toBeNull();
});

it('keeps a session that passed the code working across requests', function () {
    $this->enforceTwoStep();
    $c = tslTwoStepResident();
    $secret = tslWithTwoStep($c);

    tslPasswordStep($this, $c);
    $this->post('/login/two-step', ['code' => tslOtp($secret)])->assertRedirect('/');

    $this->get('/')->assertOk();
    $this->get('/me')->assertOk();
    $this->assertAuthenticatedAs($c);
});

it('forgets a waiting second step when someone logs in without two-step log-in', function () {
    $officer = tslTwoStepResident();
    tslWithTwoStep($officer);
    $plain = tslTwoStepResident();

    tslPasswordStep($this, $officer)->assertRedirect('/login/two-step');
    expect(session('two_step.pending'))->not->toBeNull();

    tslPasswordStep($this, $plain)->assertRedirect('/');
    $this->assertAuthenticatedAs($plain);
    expect(session('two_step.pending'))->toBeNull();
});
