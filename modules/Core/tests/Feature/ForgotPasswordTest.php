<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Logins\SendForgotLink;
use Modules\Core\Mail\PasswordLink;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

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
    expect(AuditEntry::query()->where('action', 'password_forgot_sent')->exists())->toBeTrue();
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
