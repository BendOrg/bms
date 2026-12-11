<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;

uses(RefreshDatabase::class);

const HARDENING_IP = '203.0.113.7';

function hardeningPassword(): string
{
    return 'a-long-enough-pass';
}

/** One wrong log-in from the test address, for a different email each time. */
function failFromIp($test, int $times, string $ip = HARDENING_IP): void
{
    for ($i = 0; $i < $times; $i++) {
        $test->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => "nobody{$i}@example.test", 'password' => 'wrong-password']);
    }
}

it('gives the same message for a contact without a log-in as for a wrong password', function () {
    Contact::factory()->withoutLogin()->create(['email' => 'none@example.test', 'password' => hardeningPassword()]);

    $this->post('/login', ['email' => 'none@example.test', 'password' => hardeningPassword()])
        ->assertSessionHasErrors(['email' => 'The email or password is wrong, or this log-in is switched off.']);
    $this->assertGuest();
});

it('does not block an address after nine failed log-ins', function () {
    $user = Contact::factory()->create(['password' => hardeningPassword()]);
    failFromIp($this, 9);

    expect(IpBlock::query()->count())->toBe(0);
    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => hardeningPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('blocks an address for 24 hours after ten failed log-ins across any accounts', function () {
    $user = Contact::factory()->create(['password' => hardeningPassword()]);
    failFromIp($this, 10);

    $block = IpBlock::query()->sole();
    expect($block->ip_address)->toBe(HARDENING_IP)
        ->and($block->failures)->toBe(10)
        ->and($block->blocked_until->diffInHours(now()->addDay(), true))->toBeLessThan(0.1);
    expect(AuditEntry::query()->where('subject_type', $block->getMorphClass())->where('action', 'create')->count())->toBe(1);

    // Even the right password is refused from the blocked address.
    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => hardeningPassword()])
        ->assertForbidden()->assertSee('too many failed log-ins');
    $this->assertGuest();

    // Another address is not affected.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
        ->post('/login', ['email' => $user->email, 'password' => hardeningPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('shows the blocked address a page saying until when, on the log-in and password pages', function () {
    failFromIp($this, 10);

    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])->get('/login')
        ->assertForbidden()->assertSee('too many failed log-ins')->assertSee('Secretary or Treasurer');
    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])->get('/password/set/some-token')->assertForbidden();
});

it('lets the address in again once the 24 hours are over', function () {
    $user = Contact::factory()->create(['password' => hardeningPassword()]);
    failFromIp($this, 10);

    $this->travel(25)->hours();

    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => hardeningPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('counts and blocks an IPv6 address by its /64 range', function () {
    $user = Contact::factory()->create(['password' => hardeningPassword()]);
    for ($i = 0; $i < 10; $i++) {
        failFromIp($this, 1, "2001:db8:1:2::{$i}");
    }

    expect(IpBlock::query()->sole()->ip_address)->toBe('2001:db8:1:2::/64');
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2:ffff::1'])
        ->post('/login', ['email' => $user->email, 'password' => hardeningPassword()])->assertForbidden();
    // The neighbouring /64 is someone else.
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])
        ->post('/login', ['email' => $user->email, 'password' => hardeningPassword()])->assertRedirect('/');
});

it('never blocks a whitelisted address or range', function () {
    config(['bms.ip_whitelist' => ['198.51.100.1', '203.0.113.0/24']]);
    failFromIp($this, 12);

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
    $user = Contact::factory()->create(['password' => hardeningPassword()]);
    failFromIp($this, 10);
    $block = IpBlock::query()->sole();
    $secretary = Contact::factory()->create(['access_level' => AccessLevel::Secretary->value]);

    $this->actingAs($secretary)->get('/ip-blocks')->assertOk()->assertSee(HARDENING_IP);
    $this->actingAs($secretary)->post("/ip-blocks/{$block->id}/lift", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($secretary)->post("/ip-blocks/{$block->id}/lift", ['reason' => 'The Smiths mistyped their password'])
        ->assertRedirect('/ip-blocks');

    expect($block->fresh()->withdrawn_at)->not->toBeNull()
        ->and($block->fresh()->withdrawal_reason)->toBe('The Smiths mistyped their password');

    auth()->logout();
    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => hardeningPassword()])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('keeps the blocks page from neighbours', function () {
    $neighbour = Contact::factory()->create(['access_level' => AccessLevel::Neighbour->value]);

    $this->actingAs($neighbour)->get('/ip-blocks')->assertForbidden();
});

it('refuses a log-in when Cloudflare Turnstile says no', function () {
    $this->turnstileAnswer = ['success' => false, 'error-codes' => ['invalid-input-response']];
    $user = Contact::factory()->create(['password' => hardeningPassword()]);

    $this->post('/login', ['email' => $user->email, 'password' => hardeningPassword(), 'cf-turnstile-response' => 'bad'])
        ->assertSessionHasErrors('cf-turnstile-response');
    $this->assertGuest();
});

it('sends Turnstile the secret, the token and the visitor address', function () {
    $user = Contact::factory()->create(['password' => hardeningPassword()]);

    $this->withServerVariables(['REMOTE_ADDR' => HARDENING_IP])
        ->post('/login', ['email' => $user->email, 'password' => hardeningPassword(), 'cf-turnstile-response' => 'tok']);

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
    $user = Contact::factory()->create(['password' => hardeningPassword()]);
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
