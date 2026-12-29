<?php

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Security\IpGuard;
use PragmaRX\Google2FA\Google2FA;

const HARDENING_IP = '203.0.113.7';

function lhHardeningPassword(): string
{
    return 'a-long-enough-pass';
}

/**
 * One wrong log-in from the test address, for a different email each time, numbered from $first. Addresses
 * in one IPv6 /64 share an email's count (#156), so a loop over them passes its own $first.
 */
function lhFailFromIp($test, int $times, string $ip = HARDENING_IP, int $first = 0): void
{
    for ($i = $first; $i < $first + $times; $i++) {
        $test->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => "nobody{$i}@example.test", 'password' => 'wrong-password']);
    }
}

it('gives the same message for a contact without a log-in as for a wrong password', function () {
    Contact::factory()->withoutLogin()->create(['email' => 'none@example.test', 'password' => lhHardeningPassword()]);

    $this->post('/login', ['email' => 'none@example.test', 'password' => lhHardeningPassword()])
        ->assertSessionHasErrors(['email' => 'The email or password is wrong, or this log-in is switched off.']);
    $this->assertGuest();
});

it('does not block an address after nine failed log-ins', function () {
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);
    lhFailFromIp($this, 9);

    expect(IpBlock::query()->count())->toBe(0);
    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('blocks an address for 24 hours after ten failed log-ins across any accounts', function () {
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);
    lhFailFromIp($this, 10);

    $block = IpBlock::query()->sole();
    expect($block->ip_address)->toBe(HARDENING_IP)
        ->and($block->failures)->toBe(10)
        ->and($block->blocked_until->diffInHours(now()->addDay(), true))->toBeLessThan(0.1);
    expect(AuditEntry::query()->where('subject_type', $block->getMorphClass())->where('action', 'create')->count())->toBe(1);

    // Even the right password is refused from the blocked address.
    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword()])
        ->assertForbidden()->assertSee('too many failed log-ins');
    $this->assertGuest();

    // Another address is not affected.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
        ->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('shows the blocked address a page saying until when, on the log-in and password pages', function () {
    lhFailFromIp($this, 10);

    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])->get('/login')
        ->assertForbidden()->assertSee('too many failed log-ins')->assertSee('ask a system admin');
    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])->get('/password/set/some-token')->assertForbidden();
});

it('lets the address in again once the 24 hours are over', function () {
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);
    lhFailFromIp($this, 10);

    $this->travel(25)->hours();

    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('counts and blocks an IPv6 address by its /64 range', function () {
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);
    for ($i = 0; $i < 10; $i++) {
        lhFailFromIp($this, 1, "2001:db8:1:2::{$i}", $i);
    }

    expect(IpBlock::query()->sole()->ip_address)->toBe('2001:db8:1:2::/64');
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2:ffff::1'])
        ->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword()])->assertForbidden();
    // The neighbouring /64 is someone else.
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])
        ->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword()])->assertRedirect('/');
});

it('never blocks a whitelisted address or range', function () {
    config(['bms.ip_whitelist' => ['198.51.100.1', '203.0.113.0/24']]);
    lhFailFromIp($this, 12);

    expect(IpBlock::query()->count())->toBe(0);
});

it('counts a refused password link as a failure from that address', function () {
    for ($i = 0; $i < 10; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])->post('/password/set', [
            'token' => 'not-a-token', 'email' => "nobody{$i}@example.test",
            'password' => 'a-good-new-password', 'password_confirmation' => 'a-good-new-password',
        ]);
    }

    expect(IpBlock::query()->where('ip_address', HARDENING_IP)->count())->toBe(1);
});

it('lets the Secretary lift a block with a reason, and audits it', function () {
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);
    lhFailFromIp($this, 10);
    $block = IpBlock::query()->sole();
    $secretary = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($secretary)->get('/ip-blocks')->assertOk()->assertSee(HARDENING_IP);
    $this->actingAs($secretary)->post("/ip-blocks/{$block->id}/lift", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($secretary)->post("/ip-blocks/{$block->id}/lift", ['reason' => 'The Smiths mistyped their password'])
        ->assertRedirect('/ip-blocks');

    expect($block->fresh()->withdrawn_at)->not->toBeNull()
        ->and($block->fresh()->withdrawal_reason)->toBe('The Smiths mistyped their password');

    auth()->logout();
    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('keeps the blocks page from neighbours', function () {
    $neighbour = Contact::factory()->inGroup('residents')->create();

    $this->actingAs($neighbour)->get('/ip-blocks')->assertForbidden();
});

it('refuses a log-in when Cloudflare Turnstile says no', function () {
    $this->turnstileAnswer = ['success' => false, 'error-codes' => ['invalid-input-response']];
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);

    $this->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword(), 'cf-turnstile-response' => 'bad'])
        ->assertSessionHasErrors('cf-turnstile-response');
    $this->assertGuest();
});

it('sends Turnstile the secret, the token and the visitor address', function () {
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);

    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword(), 'cf-turnstile-response' => 'tok']);

    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'turnstile/v0/siteverify')
        && $request['secret'] === config('bms.turnstile_secret_key')
        && $request['response'] === 'tok'
        && $request['remoteip'] === HARDENING_IP);
});

it('shows the Turnstile box on the log-in and password pages', function () {
    $this->get('/login')->assertSee('cf-turnstile', false)->assertSee(config('bms.turnstile_site_key'), false);
    $this->get('/password/set/some-token')->assertSee('cf-turnstile', false);
});

it('refuses a password known from data breaches', function () {
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);
    $before = $user->password;
    $token = Password::createToken($user);
    // Have I Been Pwned answers with the hash suffixes it knows; this one is "a-good-new-password".
    $suffix = strtoupper(substr(sha1('a-good-new-password'), 5));
    $this->pwnedAnswer = "{$suffix}:42\r\n";

    $this->post('/password/set', ['token' => $token, 'email' => $user->email,
        'password' => 'a-good-new-password', 'password_confirmation' => 'a-good-new-password'])
        ->assertSessionHasErrors('password');
    expect($user->fresh()->password)->toBe($before);
});

it('refuses a log-in and a password with no Turnstile token when Cloudflare says no', function () {
    $this->turnstileAnswer = ['success' => false, 'error-codes' => ['missing-input-response']];
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);

    $this->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword()])
        ->assertSessionHasErrors('cf-turnstile-response');
    $this->assertGuest();

    $token = Password::createToken($user);
    $this->post('/password/set', ['token' => $token, 'email' => $user->email,
        'password' => 'another-long-password', 'password_confirmation' => 'another-long-password'])
        ->assertSessionHasErrors('cf-turnstile-response');
    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'siteverify') && $request['response'] === '');
});

it('blocks ten failures inside a rolling 15 minutes, but not when they are spread wider', function () {
    lhFailFromIp($this, 9);
    $this->travel(14)->minutes();
    lhFailFromIp($this, 1);
    expect(IpBlock::query()->count())->toBe(1);

    lhFailFromIp($this, 9, '198.51.100.30');
    $this->travel(16)->minutes();
    lhFailFromIp($this, 1, '198.51.100.30');
    expect(IpBlock::query()->where('ip_address', '198.51.100.30')->count())->toBe(0);
});

it('never blocks a single whitelisted address, nor refuses it inside a blocked IPv6 range', function () {
    config(['bms.ip_whitelist' => ['198.51.100.1', '2001:db8:5:6::1']]);
    lhFailFromIp($this, 12, '198.51.100.1');
    expect(IpBlock::query()->count())->toBe(0);

    for ($i = 2; $i < 12; $i++) {
        lhFailFromIp($this, 1, "2001:db8:5:6::{$i}", $i);
    }
    expect(IpBlock::query()->sole()->ip_address)->toBe('2001:db8:5:6::/64');
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5:6::1'])->get('/login')->assertOk();
});

it('counts an IPv4 address written as IPv6 as that IPv4 address, and a Teredo address as the IPv4 inside it', function () {
    expect(IpGuard::subject('::ffff:203.0.113.9'))->toBe('203.0.113.9')
        ->and(IpGuard::subject('2001:0:4136:e378:8000:63bf:3fff:fdd2'))->toBe('192.0.2.45')
        ->and(IpGuard::subject('2001:db8:1:2:3:4:5:6'))->toBe('2001:db8:1:2::/64');
});

it('says plainly that log-in is switched off when a Turnstile key is missing', function () {
    config(['bms.turnstile_site_key' => '']);
    $this->get('/login')->assertStatus(503)->assertSee('TURNSTILE_SITE_KEY');

    config(['bms.turnstile_site_key' => 'site', 'bms.turnstile_secret_key' => null]);
    $user = Contact::factory()->create(['password' => lhHardeningPassword()]);
    $this->post('/login', ['email' => $user->email, 'password' => lhHardeningPassword()])
        ->assertStatus(503)->assertSee('TURNSTILE_SECRET_KEY');
    $this->assertGuest();
});

it('lifts a block over SSH with a reason, and audits it', function () {
    lhFailFromIp($this, 10);

    $this->artisan('bms:lift-ip-block', ['ip' => HARDENING_IP, 'reason' => ''])->assertFailed();
    $this->artisan('bms:lift-ip-block', ['ip' => '198.51.100.99', 'reason' => 'x'])->assertFailed();
    $this->artisan('bms:lift-ip-block', ['ip' => HARDENING_IP, 'reason' => 'Officers locked out'])->assertSuccessful();

    expect(IpBlock::query()->sole()->withdrawal_reason)->toBe('Officers locked out');
    expect(AuditEntry::query()->where('action', 'withdraw')->where('subject_type', (new IpBlock)->getMorphClass())->count())->toBe(1);
    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])->get('/login')->assertOk();
});

it('asks why a block is lifted in a pop-up that a button opens, and opens it again when refused', function () {
    lhFailFromIp($this, 10);
    $block = IpBlock::query()->sole();
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $id = "lift-block-{$block->id}";

    $html = $this->get('/ip-blocks')->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"{$id}\"")
        ->and(Str::between($html, "<dialog id=\"{$id}\"", '</dialog>'))->toContain('name="reason"');

    $this->followingRedirects()->from('/ip-blocks')->post("/ip-blocks/{$block->id}/lift", ['reason' => '', 'dialog' => $id])
        ->assertOk()->assertSee("<dialog id=\"{$id}\" data-open-on-load", false);
});

it('carries nothing of an earlier visitor\'s session into a log-in, so nobody prepares another\'s two-step secret (#440)', function () {
    $first = Contact::factory()->inGroup('residents')->create();
    $second = Contact::factory()->inGroup('residents')->create(['password' => 'a-long-enough-pass']);

    $this->actingAs($first)->get('/me/two-step')->assertOk();
    $known = session('two_step.new_secret');
    expect($known)->toBeString();

    // The second person logs in on the same browser, the first never having logged out.
    $this->post('/login', ['email' => $second->email, 'password' => 'a-long-enough-pass'])->assertRedirect();
    $this->assertAuthenticatedAs($second);
    expect(session()->has('two_step.new_secret'))->toBeFalse();
    $this->get('/me/two-step')->assertOk()->assertDontSee(trim(chunk_split($known, 4, ' ')));
});

it('carries nothing of an earlier session past the second step either (#440)', function () {
    $person = Contact::factory()->inGroup('residents')->create(['password' => 'a-long-enough-pass']);
    $secret = (new Google2FA)->generateSecretKey(32);
    TwoStepLogin::forceCreate(['contact_id' => $person->id, 'secret' => $secret, 'confirmed_at' => now()]);

    $this->withSession(['left.behind' => 'x'])->post('/login', ['email' => $person->email, 'password' => 'a-long-enough-pass'])->assertRedirect('/login/two-step');
    $this->post('/login/two-step', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect();

    $this->assertAuthenticatedAs($person);
    expect(session()->has('left.behind'))->toBeFalse()->and(session()->has('two_step.pending'))->toBeFalse();
    $this->get('/me')->assertOk();
});

it('names the session cookie __Host- on a secure site, so no other site under the domain can plant one (#440)', function (array $env, string $name) {
    $before = [];
    foreach ($env + ['SESSION_COOKIE' => null, 'APP_NAME' => 'Bend BMS'] as $key => $value) {
        $before[$key] = $_SERVER[$key] ?? null;
        $before["env.{$key}"] = $_ENV[$key] ?? null;
        if ($value === null) {
            unset($_SERVER[$key], $_ENV[$key]);
        } else {
            $_SERVER[$key] = $_ENV[$key] = $value;
        }
    }
    try {
        $config = require base_path('config/session.php');
    } finally {
        foreach (array_keys($env + ['SESSION_COOKIE' => null, 'APP_NAME' => 'x']) as $key) {
            unset($_SERVER[$key], $_ENV[$key]);
            if ($before[$key] !== null) {
                $_SERVER[$key] = $before[$key];
            }
            if ($before["env.{$key}"] !== null) {
                $_ENV[$key] = $before["env.{$key}"];
            }
        }
    }

    expect($config['cookie'])->toBe($name);
})->with([
    'a server' => [['SESSION_SECURE_COOKIE' => 'true', 'SESSION_PATH' => '/', 'SESSION_DOMAIN' => 'null'], '__Host-bend-bms-session'],
    'a local machine without HTTPS' => [['SESSION_SECURE_COOKIE' => 'false', 'SESSION_PATH' => '/', 'SESSION_DOMAIN' => 'null'], 'bend-bms-session'],
    'a cookie for the whole domain' => [['SESSION_SECURE_COOKIE' => 'true', 'SESSION_PATH' => '/', 'SESSION_DOMAIN' => 'bend.org.au'], 'bend-bms-session'],
]);
