<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Modules\Core\Http\Controllers\LoginController;
use Modules\Core\Models\Contact;
use Modules\Core\Security\LoginThrottle;
use Modules\Core\Security\TurnstileNotConfigured;

uses(RefreshDatabase::class);

it('knows Cloudflare\'s published test keys', function () {
    foreach (['1x00000000000000000000AA', '2x00000000000000000000AB', '1x00000000000000000000BB', '3x00000000000000000000FF',
        '1x0000000000000000000000000000000AA', '2x0000000000000000000000000000000AA', '3x0000000000000000000000000000000AA'] as $key) {
        expect(TurnstileNotConfigured::isTestKey($key))->toBeTrue($key);
    }
    expect(TurnstileNotConfigured::isTestKey('0x4AAAAAAAmadeUpRealKey'))->toBeFalse();
});

it('switches log-in off on production while the test keys are in .env', function () {
    $this->app->detectEnvironment(fn () => 'production');
    $this->get('/login')->assertStatus(503)->assertSee('test keys');

    config(['bms.turnstile_site_key' => '0x4AAAAAAAmadeUpSiteKey', 'bms.turnstile_secret_key' => '0x4AAAAAAAmadeUpSecretKey']);
    $this->get('/login')->assertOk();
});

it('refuses a token solved for another site when the keys are real', function () {
    config(['bms.turnstile_site_key' => '0x4AAAAAAAmadeUpSiteKey', 'bms.turnstile_secret_key' => '0x4AAAAAAAmadeUpSecretKey', 'app.url' => 'https://bms.example.test']);
    $user = Contact::factory()->create(['password' => 'a-long-enough-pass']);

    $this->turnstileAnswer = ['success' => true, 'hostname' => 'elsewhere.example.test'];
    $this->post('/login', ['email' => $user->email, 'password' => 'a-long-enough-pass'])->assertSessionHasErrors('cf-turnstile-response');
    $this->assertGuest();

    $this->turnstileAnswer = ['success' => true, 'hostname' => 'bms.example.test'];
    $this->post('/login', ['email' => $user->email, 'password' => 'a-long-enough-pass'])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('says a log-in is paused without asking Cloudflare', function () {
    $user = Contact::factory()->create(['password' => 'a-long-enough-pass']);
    for ($i = 0; $i < config('bms.login_max_attempts'); $i++) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertSessionHasErrors(['email' => LoginController::FAILED]);
    }

    $asked = Http::recorded()->count();
    $this->post('/login', ['email' => $user->email, 'password' => 'a-long-enough-pass'])->assertSessionHasErrors(['email' => LoginThrottle::pausedMessage()]);
    $this->assertGuest();
    expect(Http::recorded()->count())->toBe($asked);
});
