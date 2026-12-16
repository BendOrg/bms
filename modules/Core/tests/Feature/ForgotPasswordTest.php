<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Logins\SendForgotLink;
use Modules\Core\Mail\PasswordLink;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;

uses(RefreshDatabase::class);

it('renders the forgot mail with its link and 24 hours', function () {
    $html = (new PasswordLink('Ann Lee', 'https://bms.example.org/password/set/abc', 24))->render();

    expect($html)->toContain('https://bms.example.org/password/set/abc')
        ->toContain('24 hours')
        ->toContain('Forgot your password?')
        ->not->toContain('system admin');
});

it('sends a link that sets the password', function () {
    Mail::fake();
    $user = Contact::factory()->create();

    (new SendForgotLink($user->id))->handle();

    Mail::assertSent(PasswordLink::class, fn ($m) => $m->hasTo($user->email) && $m->hours === 24);
    $sent = Mail::sent(PasswordLink::class)->first();
    parse_str(parse_url($sent->url, PHP_URL_QUERY), $query);
    $token = basename(parse_url($sent->url, PHP_URL_PATH));

    $this->post('/password/set', ['token' => $token, 'email' => $query['email'], 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertRedirect('/login');
    expect(AuditEntry::query()->where('action', 'password_forgot_sent')->sole()->text())->toBe("A forgot-password link was sent to {$user->email}.");
});

it('frees the window and audits when the job fails outside its own handling', function () {
    $user = Contact::factory()->create();
    Cache::put(SendForgotLink::windowKey($user->id), true, 900);

    (new SendForgotLink($user->id))->failed(new RuntimeException('database gone'));

    expect(Cache::has(SendForgotLink::windowKey($user->id)))->toBeFalse();
    expect(AuditEntry::query()->where('action', 'password_link_failed')->sole()->summary)->toContain((string) $user->id)->toContain('RuntimeException');
});

it('builds the answer from the link lifetime in config', function () {
    Queue::fake();
    config(['bms.password_link_hours' => 48]);

    forgot($this, 'nobody@example.test')->assertSessionHas('status', str_replace('24 hours', '48 hours', FORGOT_ANSWER));
});

it('clears the window and the token when the mail fails', function () {
    $user = Contact::factory()->create();
    Cache::put(SendForgotLink::windowKey($user->id), true, 900);
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));

    (new SendForgotLink($user->id))->handle();

    expect(Cache::has(SendForgotLink::windowKey($user->id)))->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->exists())->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'password_link_failed')->exists())->toBeTrue()
        ->and(AuditEntry::query()->where('action', 'password_forgot_sent')->exists())->toBeFalse();
});

it('sends nothing to a log-in switched off since the request', function () {
    Mail::fake();
    $user = Contact::factory()->create(['active' => false]);

    (new SendForgotLink($user->id))->handle();

    Mail::assertNothingSent();
});

it('empties the queue every minute', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($e) => str_contains($e->command, 'queue:work') && str_contains($e->command, '--stop-when-empty'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *');
});

const FORGOT_ANSWER = 'If this email has a BMS log-in, we have sent it a link to choose a new password. The link works once, for 24 hours. Check your spam folder if nothing arrives.';
const FORGOT_IP = '203.0.113.9';

/** One request on the forgot page, from the test address unless another is given. */
function forgot($test, string $email, string $ip = FORGOT_IP)
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->from('/password/forgot')->post('/password/forgot', ['email' => $email]);
}

function forgotAudits(string $action): int
{
    return AuditEntry::query()->where('module', 'core')->where('action', $action)->count();
}

it('links to the forgot page from the log-in page', function () {
    $this->get('/login')->assertOk()->assertSee('href="/password/forgot"', false)->assertSee('Forgot your password?');
    $this->get('/password/forgot')->assertOk()->assertSee('cf-turnstile', false)->assertSee('Send me a link');
});

it('queues a link for each kind of working log-in', function (string $state) {
    Queue::fake();
    $factory = Contact::factory();
    $login = ($state === '' ? $factory : $factory->{$state}())->create();

    forgot($this, $login->email)->assertRedirect('/password/forgot')->assertSessionHas('status', FORGOT_ANSWER)->assertSessionHasNoErrors();

    Queue::assertPushed(SendForgotLink::class, fn ($job) => $job->contactId === $login->id);
    $entry = AuditEntry::query()->where('action', 'password_forgot_requested')->sole();
    expect($entry->text())->toBe("Forgot-password link requested for {$login->email}.");
})->with(['user' => '', 'system admin' => 'systemAdmin', 'leaving user' => 'leavingUser']);

it('matches the email in other letters and spaces', function () {
    Queue::fake();
    $login = Contact::factory()->create(['email' => 'ann@example.org']);

    forgot($this, '  Ann@Example.ORG ')->assertSessionHas('status', FORGOT_ANSWER)->assertSessionHasNoErrors();

    Queue::assertPushed(SendForgotLink::class, fn ($job) => $job->contactId === $login->id);
});

it('gives the same answer and queues nothing for an email without a working log-in', function () {
    Queue::fake();
    Contact::factory()->withoutLogin()->create(['email' => 'none@example.test']);
    Contact::factory()->create(['email' => 'off@example.test', 'active' => false]);
    Contact::factory()->create(['email' => 'gone@example.test'])->withdraw('Moved away');

    foreach (['nobody@example.test', 'none@example.test', 'off@example.test', 'gone@example.test'] as $email) {
        forgot($this, $email)->assertRedirect('/password/forgot')->assertSessionHas('status', FORGOT_ANSWER)->assertSessionHasNoErrors();
    }

    Queue::assertNothingPushed();
    expect(forgotAudits('password_forgot_unknown'))->toBe(4)
        ->and(AuditEntry::query()->where('action', 'password_forgot_unknown')->first()->text())
        ->toBe('Forgot-password request for nobody@example.test: no log-in.');
});

it('queues only the log-in when a contact without one shares its email', function () {
    Queue::fake();
    $login = Contact::factory()->create(['email' => 'shared@example.test']);
    Contact::factory()->withoutLogin()->create(['email' => 'shared@example.test']);

    forgot($this, 'shared@example.test')->assertSessionHas('status', FORGOT_ANSWER);

    Queue::assertPushedTimes(SendForgotLink::class, 1);
    Queue::assertPushed(SendForgotLink::class, fn ($job) => $job->contactId === $login->id);
});

it('queues one link per log-in in 15 minutes', function () {
    Queue::fake();
    $login = Contact::factory()->create();

    forgot($this, $login->email)->assertSessionHas('status', FORGOT_ANSWER);
    forgot($this, $login->email)->assertSessionHas('status', FORGOT_ANSWER)->assertSessionHasNoErrors();

    Queue::assertPushedTimes(SendForgotLink::class, 1);
    expect(forgotAudits('password_forgot_throttled'))->toBe(1)
        ->and(AuditEntry::query()->where('action', 'password_forgot_throttled')->sole()->text())
        ->toBe("Forgot-password request for {$login->email} within 15 minutes of the last one: no mail sent.");

    $this->travel(16)->minutes();
    forgot($this, $login->email)->assertSessionHas('status', FORGOT_ANSWER);

    Queue::assertPushedTimes(SendForgotLink::class, 2);
});

it('refuses a sixth request from one address in an hour', function () {
    Queue::fake();

    for ($i = 0; $i < 5; $i++) {
        forgot($this, "nobody{$i}@example.test")->assertSessionHas('status', FORGOT_ANSWER)->assertSessionHasNoErrors();
    }
    forgot($this, 'nobody5@example.test')
        ->assertSessionHasErrors(['email' => 'Too many requests from your internet address. Please try again in an hour.'])
        ->assertSessionMissing('status');

    expect(forgotAudits('password_forgot_unknown'))->toBe(5);
    // Another address is not affected.
    forgot($this, 'nobody6@example.test', '198.51.100.20')->assertSessionHas('status', FORGOT_ANSWER)->assertSessionHasNoErrors();
});

it('does not limit a whitelisted address', function () {
    Queue::fake();
    config(['bms.ip_whitelist' => [FORGOT_IP]]);
    $logins = Contact::factory()->count(6)->create();

    foreach ($logins as $login) {
        forgot($this, $login->email)->assertSessionHas('status', FORGOT_ANSWER)->assertSessionHasNoErrors();
    }

    Queue::assertPushedTimes(SendForgotLink::class, 6);
});

it('never counts a request towards an IP block', function () {
    Queue::fake();
    config(['bms.forgot_max_per_ip_hour' => 20]);

    for ($i = 0; $i < 11; $i++) {
        forgot($this, "nobody{$i}@example.test")->assertSessionHas('status', FORGOT_ANSWER);
    }

    expect(IpBlock::query()->count())->toBe(0);
});

it('needs the robot check', function () {
    Queue::fake();
    $this->turnstileAnswer = ['success' => false];
    $login = Contact::factory()->create();

    forgot($this, $login->email)->assertSessionHasErrors('cf-turnstile-response');

    Queue::assertNothingPushed();
});

it('sends a logged-in person away', function () {
    Queue::fake();
    $login = Contact::factory()->create();

    $this->actingAs($login)->post('/password/forgot', ['email' => $login->email])->assertRedirect();

    Queue::assertNothingPushed();
    expect(AuditEntry::query()->where('action', 'like', 'password_forgot%')->exists())->toBeFalse();
});

it('lands a new log-in on My details after a forgot reset', function () {
    Mail::fake();
    $login = Contact::factory()->create(['password' => null, 'password_set_at' => null, 'details_confirmed_at' => null]);

    forgot($this, $login->email)->assertSessionHas('status', FORGOT_ANSWER);

    $sent = Mail::sent(PasswordLink::class)->first();
    $token = basename(parse_url($sent->url, PHP_URL_PATH));
    $this->post('/password/set', ['token' => $token, 'email' => $login->email, 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertRedirect('/login');
    $this->post('/login', ['email' => $login->email, 'password' => 'a-long-enough-pass'])->assertRedirect('/');
    $this->get('/')->assertRedirect('/me');
});

it('points a refused link to the forgot page', function () {
    $this->post('/password/set', ['token' => 'not-a-token', 'email' => 'nobody@example.test', 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertSessionHasErrors(['email' => 'This link has already been used, has expired, or is not valid. Ask for a new one with Forgot your password?']);
    $this->get('/password/set/x')->assertOk()->assertSee('href="/password/forgot"', false);
});

it('shows the answer on the forgot page even without a referrer', function () {
    Queue::fake();

    $this->post('/password/forgot', ['email' => 'nobody@example.test'])
        ->assertRedirect('/password/forgot')->assertSessionHas('status', FORGOT_ANSWER);
});

it('refuses a link for a log-in switched off since it was sent (#163)', function () {
    $login = Contact::factory()->create(['password' => null, 'password_set_at' => null]);
    $token = Password::broker()->createToken($login);
    $login->active = false;
    $login->save();

    $this->post('/password/set', ['token' => $token, 'email' => $login->email, 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertSessionHasErrors('email');
    expect($login->fresh()->password)->toBeNull();
});
