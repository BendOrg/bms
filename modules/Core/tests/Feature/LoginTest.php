<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

function loginAuditActions(): array
{
    return AuditEntry::query()->where('module', 'core')->orderBy('seq')->pluck('action')->all();
}

function loginGoodPassword(): string
{
    return 'a-long-enough-pass';
}

function loginNewUser(array $state = []): Contact
{
    return Contact::factory()->create(['password' => loginGoodPassword()] + $state);
}

it('sends a visitor who is not logged in to the log-in page', function () {
    $this->get('/')->assertRedirect('/login');
});

it('shows the log-in page', function () {
    $this->get('/login')->assertOk()->assertSee('Log in');
});

it('logs in with the right password and writes login', function () {
    $user = loginNewUser();

    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
    expect(loginAuditActions())->toContain('login');
    $this->get('/')->assertOk()->assertSee($user->name);
});

it('writes login_failed for a wrong password, with the email and never the password', function () {
    $user = loginNewUser();

    $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'wrong-wrong-wrong'])
        ->assertRedirect('/login')->assertSessionHasErrors('email');

    $this->assertGuest();
    $entry = AuditEntry::query()->where('action', 'login_failed')->first();
    expect($entry->text())->toContain($user->email)->not->toContain('wrong-wrong-wrong');
});

it('refuses the 6th try within 15 minutes even with the right password, and recovers later', function () {
    $user = loginNewUser();

    foreach (range(1, 5) as $i) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-wrong-wrong']);
    }
    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertSessionHasErrors('email');
    $this->assertGuest();
    expect(loginAuditActions())->toContain('login_paused');

    $this->travel(16)->minutes();

    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('does not let a switched-off user log in', function () {
    $user = loginNewUser();
    $user->active = false;
    $user->save();

    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(loginAuditActions())->toContain('login_failed');
});

it('logs out a user who is switched off while logged in, on the next request', function () {
    $user = loginNewUser();
    $this->actingAs($user)->get('/')->assertOk();

    $user->active = false;
    $user->save();

    $this->get('/')->assertRedirect('/login');
    $this->assertGuest();
});

it('logs out and writes logout', function () {
    $user = loginNewUser();

    $this->actingAs($user)->post('/logout')->assertRedirect('/login');

    $this->assertGuest();
    expect(loginAuditActions())->toContain('logout');
});

it('writes exactly one logout entry and no empty update when logging out', function () {
    $user = loginNewUser();
    $before = AuditEntry::query()->count();

    $this->actingAs($user)->post('/logout')->assertRedirect('/login');

    $new = AuditEntry::query()->where('seq', '>', AuditEntry::query()->orderBy('seq')->skip($before - 1)->value('seq'))->pluck('action')->all();
    expect($new)->toBe(['logout']);
});

it('lets an auditor log out but still refuses their other writes', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create(['password' => loginGoodPassword()]);

    $this->actingAs($auditor)->post('/logout')->assertRedirect('/login');
    $this->assertGuest();

    $this->actingAs($auditor)->patch('/me', ['first_name' => 'Changed'])->assertForbidden();
    expect($auditor->fresh()->first_name)->not->toBe('Changed');
});

it('refuses a password shorter than 12 characters on the set-password form', function () {
    $user = loginNewUser();
    $token = Password::createToken($user);

    $this->from("/password/set/{$token}")
        ->post('/password/set', ['token' => $token, 'email' => $user->email, 'password' => 'elevenchars', 'password_confirmation' => 'elevenchars'])
        ->assertSessionHasErrors('password');

    // The link was not used up by the refusal.
    $this->post('/password/set', ['token' => $token, 'email' => $user->email, 'password' => loginGoodPassword().'x', 'password_confirmation' => loginGoodPassword().'x'])
        ->assertRedirect('/login');
});

it('sets the password from a link once, and refuses the second use', function () {
    $user = loginNewUser();
    $token = Password::createToken($user);
    $new = 'brand-new-password-1';

    $this->get("/password/set/{$token}?email=".urlencode($user->email))->assertOk()->assertSee($user->email);

    $this->post('/password/set', ['token' => $token, 'email' => $user->email, 'password' => $new, 'password_confirmation' => $new])
        ->assertRedirect('/login');
    expect(Auth::validate(['email' => $user->email, 'password' => $new]))->toBeTrue()
        ->and(loginAuditActions())->toContain('password_set');

    $this->post('/password/set', ['token' => $token, 'email' => $user->email, 'password' => 'another-password-22', 'password_confirmation' => 'another-password-22'])
        ->assertSessionHasErrors('email');
    expect(loginAuditActions())->toContain('password_link_refused')
        ->and(Auth::validate(['email' => $user->email, 'password' => $new]))->toBeTrue();
});

it('refuses a link older than 24 hours and accepts one 23 hours old', function () {
    $user = loginNewUser();
    $old = Password::createToken($user);

    $this->travel(24)->hours();
    $this->travel(1)->minutes();

    $this->post('/password/set', ['token' => $old, 'email' => $user->email, 'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1'])
        ->assertSessionHasErrors('email');
    expect(loginAuditActions())->toContain('password_link_refused');
    expect(Auth::validate(['email' => $user->email, 'password' => loginGoodPassword()]))->toBeTrue();

    $this->travelBack();
    $fresh = Password::createToken($user);
    $this->travel(23)->hours();

    $this->post('/password/set', ['token' => $fresh, 'email' => $user->email, 'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1'])
        ->assertRedirect('/login');
    expect(Auth::validate(['email' => $user->email, 'password' => 'brand-new-password-1']))->toBeTrue();
});

it('keeps the link expiry equal to bms.password_link_hours in minutes', function () {
    expect(config('auth.passwords.users.expire'))->toBe(config('bms.password_link_hours') * 60)->toBe(1440);
});

it('gives no long-lived cookie even if remember=1 is posted by hand', function () {
    $user = loginNewUser();

    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword(), 'remember' => '1'])
        ->assertRedirect('/')
        ->assertCookieMissing(Auth::guard()->getRecallerName());
});

it('rotates the remember token when a password is set from a link', function () {
    $user = loginNewUser(['remember_token' => 'old-remember-token']);
    $token = Password::createToken($user);

    $this->post('/password/set', ['token' => $token, 'email' => $user->email, 'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1'])
        ->assertRedirect('/login');

    expect($user->fresh()->remember_token)->not->toBe('old-remember-token')->not->toBeEmpty();
});

it('writes login_paused once per lockout, not on every refused request', function () {
    $user = loginNewUser();
    foreach (range(1, 5) as $i) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-wrong-wrong']);
    }
    foreach (range(1, 4) as $i) {
        $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertSessionHasErrors('email');
    }

    expect(array_count_values(loginAuditActions())['login_paused'])->toBe(1);
});

it('limits POST /login per IP so rotating emails get stopped', function () {
    // The address is whitelisted, so the 24-hour IP block (#78) stays out of the way of this per-minute limit.
    config(['bms.ip_whitelist' => ['127.0.0.1']]);
    foreach (range(1, 30) as $i) {
        $this->post('/login', ['email' => "n{$i}@example.com", 'password' => 'wrong-wrong-wrong'])->assertSessionHasErrors('email');
    }

    $this->post('/login', ['email' => 'n31@example.com', 'password' => 'wrong-wrong-wrong'])->assertStatus(429);
});

it('keeps the pause for 15 minutes from the 5th wrong try', function () {
    $user = loginNewUser();
    foreach (range(1, 5) as $i) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-wrong-wrong']);
        if ($i < 5) {
            $this->travel(3.5)->minutes();
        }
    }

    $this->travel(14)->minutes();
    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertSessionHasErrors('email');
    $this->assertGuest();

    $this->travel(2)->minutes();
    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertRedirect('/');
});

it('refuses a password longer than 72 characters', function () {
    $user = loginNewUser();
    $token = Password::createToken($user);
    $long = str_repeat('a', 73);

    $this->post('/password/set', ['token' => $token, 'email' => $user->email, 'password' => $long, 'password_confirmation' => $long])
        ->assertSessionHasErrors('password');
});

it('does not let a withdrawn user log in', function () {
    $user = loginNewUser();
    $user->withdrawn_at = now();
    $user->save();

    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('never sends someone to a partial after log-in', function () {
    $user = loginNewUser();
    Route::middleware(['web', 'auth'])->get('/partials/test-fragment', fn () => 'fragment');

    $this->get('/partials/test-fragment')->assertRedirect('/login');
    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertRedirect('/');
});

it('sends someone back to the page they asked for', function () {
    $user = loginNewUser();
    Route::middleware(['web', 'auth'])->get('/_t/page', fn () => 'ok');

    $this->get('/_t/page')->assertRedirect('/login');
    $this->post('/login', ['email' => $user->email, 'password' => loginGoodPassword()])->assertRedirect('/_t/page');
});
