<?php

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Modules\Core\Http\Controllers\LoginController;
use Modules\Core\Logins\WorkingLogin;
use Modules\Core\Mail\LoginPaused;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Security\KnownBrowser;
use Modules\Core\Security\LoginThrottle;

function lalAccountLimitUser(): Contact
{
    return Contact::factory()->create(['email' => 'jose@example.test', 'password' => 'a-long-enough-pass']);
}

function lalLoginFrom($test, string $ip, string $email, string $password)
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['email' => $email, 'password' => $password]);
}

it('counts every address of one IPv6 /64 as one for an email', function () {
    $user = lalAccountLimitUser();
    $max = config('bms.login_max_attempts');

    for ($i = 1; $i <= $max; $i++) {
        lalLoginFrom($this, "2001:db8:1:2::{$i}", $user->email, 'wrong-password')->assertSessionHasErrors(['email' => WorkingLogin::FAILED]);
    }

    lalLoginFrom($this, '2001:db8:1:2::99', $user->email, 'a-long-enough-pass')->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
    $this->assertGuest();
});

it('pauses a log-in after too many wrong passwords from many addresses and ways of writing its email, and mails its owner', function () {
    Mail::fake();
    config(['bms.login_account_max_attempts' => 3]);
    $user = lalAccountLimitUser();

    // Each try comes from its own address, and one writes the email in letters the database takes as the same.
    lalLoginFrom($this, '203.0.113.1', 'jose@example.test', 'wrong-1')->assertSessionHasErrors(['email' => WorkingLogin::FAILED]);
    lalLoginFrom($this, '203.0.113.2', 'JOSE@example.test', 'wrong-2')->assertSessionHasErrors(['email' => WorkingLogin::FAILED]);
    lalLoginFrom($this, '203.0.113.3', 'josē@example.test', 'wrong-3')->assertSessionHasErrors(['email' => WorkingLogin::FAILED]);
    Mail::assertSent(LoginPaused::class, fn ($m) => $m->hasTo('jose@example.test'));

    // Even the right password, from a fresh address, waits out the pause.
    lalLoginFrom($this, '203.0.113.4', 'jose@example.test', 'a-long-enough-pass')->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
    $this->assertGuest();
    Mail::assertSent(LoginPaused::class, 1);
    expect(AuditEntry::query()->where('action', 'login_paused')->count())->toBe(1);

    $this->travel(config('bms.login_lockout_minutes') + 1)->minutes();
    lalLoginFrom($this, '203.0.113.5', 'jose@example.test', 'a-long-enough-pass')->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('gives a log-in its tries back once it logs in', function () {
    config(['bms.login_account_max_attempts' => 3]);
    $user = lalAccountLimitUser();

    lalLoginFrom($this, '203.0.113.1', $user->email, 'wrong-1');
    lalLoginFrom($this, '203.0.113.2', $user->email, 'wrong-2');
    lalLoginFrom($this, '203.0.113.3', $user->email, 'a-long-enough-pass')->assertRedirect('/');
    $this->post('/logout');

    lalLoginFrom($this, '203.0.113.4', $user->email, 'wrong-3');
    lalLoginFrom($this, '203.0.113.5', $user->email, 'wrong-4');
    lalLoginFrom($this, '203.0.113.6', $user->email, 'a-long-enough-pass')->assertRedirect('/');
});

it('caps log-in posts per IPv6 /64, not per single address', function () {
    config(['bms.ip_block_failures' => 1000]);
    $limit = config('bms.login_posts_per_minute');

    for ($i = 1; $i <= $limit; $i++) {
        lalLoginFrom($this, "2001:db8:5:6::{$i}", "nobody{$i}@example.test", 'wrong')->assertStatus(302);
    }
    lalLoginFrom($this, '2001:db8:5:6::ffff', 'someone@example.test', 'wrong')->assertStatus(429);
});

it('checks a password against a hash even for an email without a log-in, so the time tells nothing (#157)', function () {
    $hash = LoginController::dummyHash();
    expect(Hash::info($hash)['algoName'])->toBe('bcrypt')->and(LoginController::dummyHash())->toBe($hash);

    Hash::partialMock()->shouldReceive('check')->once()->with('some-password', $hash)->andReturnFalse();
    lalLoginFrom($this, '203.0.113.1', 'nobody-here@example.test', 'some-password')->assertSessionHasErrors(['email' => WorkingLogin::FAILED]);
});

it('pauses an email without a log-in after as many wrong tries, so the answer tells nothing (#320)', function () {
    Mail::fake();
    config(['bms.login_account_max_attempts' => 3]);
    lalAccountLimitUser();

    foreach (['jose@example.test', 'nobody@example.test'] as $email) {
        foreach (range(1, 3) as $i) {
            lalLoginFrom($this, "203.0.113.{$i}", $email, "wrong-{$i}")->assertSessionHasErrors(['email' => WorkingLogin::FAILED]);
        }
        lalLoginFrom($this, '203.0.113.9', $email, 'wrong-4')->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
        lalLoginFrom($this, '203.0.113.10', strtoupper($email), 'wrong-5')->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
    }
    // Only the log-in's owner is mailed; nobody owns the other email.
    Mail::assertSent(LoginPaused::class, 1);
});

it('lets the right password in during a pause from a browser that logged in before (#320)', function () {
    Mail::fake();
    config(['bms.login_account_max_attempts' => 3]);
    $user = lalAccountLimitUser();
    $cookie = lalLoginFrom($this, '198.51.100.7', $user->email, 'a-long-enough-pass')->assertRedirect('/')->getCookie(KnownBrowser::COOKIE);
    expect($cookie)->not->toBeNull();
    $this->post('/logout');
    $this->assertGuest();

    foreach (range(1, 3) as $i) {
        lalLoginFrom($this, "203.0.113.{$i}", $user->email, "wrong-{$i}");
    }
    // A browser that never logged in waits out the pause, right password or not.
    lalLoginFrom($this, '203.0.113.20', $user->email, 'a-long-enough-pass')->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
    $this->assertGuest();
    // So does a wrong password from the known browser, and a cookie made for someone else.
    $other = Contact::factory()->create(['email' => 'other@example.test', 'password' => 'a-long-enough-pass']);
    $othersCookie = lalLoginFrom($this, '198.51.100.8', $other->email, 'a-long-enough-pass')->getCookie(KnownBrowser::COOKIE);
    $this->post('/logout');
    $this->withCookie(KnownBrowser::COOKIE, $othersCookie->getValue());
    lalLoginFrom($this, '198.51.100.8', $user->email, 'a-long-enough-pass')->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
    $this->assertGuest();

    $this->withCookie(KnownBrowser::COOKIE, $cookie->getValue());
    lalLoginFrom($this, '198.51.100.7', $user->email, 'wrong-again')->assertSessionHasErrors(['email' => WorkingLogin::FAILED]);
    lalLoginFrom($this, '198.51.100.7', $user->email, 'a-long-enough-pass')->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('ends the pause when a password is set from a mailed link (#320)', function () {
    Mail::fake();
    config(['bms.login_account_max_attempts' => 3]);
    $user = lalAccountLimitUser();
    foreach (range(1, 3) as $i) {
        lalLoginFrom($this, "203.0.113.{$i}", $user->email, "wrong-{$i}");
    }
    lalLoginFrom($this, '203.0.113.20', $user->email, 'a-long-enough-pass')->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);

    $token = Password::broker()->createToken($user);
    $this->post('/password/set', ['token' => $token, 'email' => $user->email, 'password' => 'a-new-long-pass', 'password_confirmation' => 'a-new-long-pass'])
        ->assertSessionHasNoErrors()->assertRedirect('/login');

    lalLoginFrom($this, '203.0.113.21', $user->email, 'a-new-long-pass')->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

/** Logs in once from a browser and returns its known-browser cookie value, logged out again. */
function lalKnownBrowserCookie($test, Contact $user, string $password = 'a-long-enough-pass'): string
{
    $cookie = lalLoginFrom($test, '198.51.100.7', $user->email, $password)->assertRedirect('/')->getCookie(KnownBrowser::COOKIE);
    $test->post('/logout');

    return (string) $cookie->getValue();
}

function lalPauseAccount($test, Contact $user): void
{
    foreach (range(1, config('bms.login_account_max_attempts')) as $i) {
        lalLoginFrom($test, "203.0.113.{$i}", $user->email, "wrong-{$i}");
    }
}

it('refuses a made-up known-browser cookie during a pause (#320)', function () {
    config(['bms.login_account_max_attempts' => 3]);
    Mail::fake();
    $user = lalAccountLimitUser();
    lalPauseAccount($this, $user);

    foreach ([(string) $user->id, "{$user->id}.".str_repeat('0', 64)] as $forged) {
        $this->withCookie(KnownBrowser::COOKIE, $forged);
        lalLoginFrom($this, '198.51.100.7', $user->email, 'a-long-enough-pass')->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
        $this->assertGuest();
    }
});

it('forgets every known browser of a log-in when its password is set or its sessions end (#320)', function (string $how) {
    config(['bms.login_account_max_attempts' => 3]);
    Mail::fake();
    $user = lalAccountLimitUser();
    $cookie = lalKnownBrowserCookie($this, $user);
    $password = 'a-long-enough-pass';

    if ($how === 'password') {
        $password = 'a-new-long-pass';
        $token = Password::broker()->createToken($user);
        $this->post('/password/set', ['token' => $token, 'email' => $user->email, 'password' => $password, 'password_confirmation' => $password])
            ->assertSessionHasNoErrors();
    } else {
        $fresh = $user->fresh();
        $fresh->active = false;
        $fresh->save();
        $fresh->active = true;
        $fresh->save();
    }
    lalPauseAccount($this, $user);

    $this->withCookie(KnownBrowser::COOKIE, $cookie);
    lalLoginFrom($this, '198.51.100.7', $user->email, $password)->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
    $this->assertGuest();
})->with(['password', 'switched off and on']);

it('counts wrong passwords from a known browser during a pause, to a limit of their own (#320)', function () {
    config(['bms.login_account_max_attempts' => 3, 'bms.login_known_browser_max_attempts' => 2]);
    Mail::fake();
    $user = lalAccountLimitUser();
    $cookie = lalKnownBrowserCookie($this, $user);
    lalPauseAccount($this, $user);

    $this->withCookie(KnownBrowser::COOKIE, $cookie);
    lalLoginFrom($this, '198.51.100.7', $user->email, 'wrong-a')->assertSessionHasErrors(['email' => WorkingLogin::FAILED]);
    lalLoginFrom($this, '198.51.100.8', $user->email, 'wrong-b')->assertSessionHasErrors(['email' => WorkingLogin::FAILED]);
    lalLoginFrom($this, '198.51.100.9', $user->email, 'a-long-enough-pass')->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
    $this->assertGuest();
});
