<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['bms.turnstile_site_key' => '1x00000000000000000000AA', 'bms.turnstile_secret_key' => '1x0000000000000000000000000000000AA']);
});

it('sends frame, sniffing and referrer protection on every web page', function () {
    $response = $this->get('/login');

    $response->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'same-origin')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
});

it('sends the content security policy in report-only mode, with a nonce that the page uses', function () {
    $response = $this->get('/login');

    $csp = (string) $response->headers->get('Content-Security-Policy-Report-Only');
    expect($csp)->toContain("default-src 'self'")
        ->toContain('https://challenges.cloudflare.com')
        ->toContain("frame-ancestors 'none'")
        ->toContain("object-src 'none'")
        ->toContain("base-uri 'self'")
        ->not->toContain('unsafe-inline')
        ->not->toContain('unsafe-eval');

    preg_match("/'nonce-([^']+)'/", $csp, $m);
    expect($m[1] ?? '')->not->toBe('');
    $html = $response->getContent();
    expect($html)->toContain('nonce="'.$m[1].'"')
        ->toMatch('#<script[^>]+nonce="'.preg_quote($m[1], '#').'"[^>]+challenges\.cloudflare\.com|<script[^>]+challenges\.cloudflare\.com[^>]+nonce="'.preg_quote($m[1], '#').'"#');
});

it('uses a fresh nonce for each request', function () {
    $first = (string) $this->get('/login')->headers->get('Content-Security-Policy-Report-Only');
    $second = (string) $this->get('/login')->headers->get('Content-Security-Policy-Report-Only');

    expect($first)->not->toBe($second);
});

it('sends the headers on a page that needs a log-in, when it sends a guest away', function () {
    $this->get('/')
        ->assertRedirect()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'same-origin');
});

it('sends HSTS only in the environments the config names', function () {
    $this->get('/login')->assertHeaderMissing('Strict-Transport-Security');

    config(['bms.hsts_environments' => ['testing']]);
    $this->get('/login')->assertHeader('Strict-Transport-Security', 'max-age='.config('bms.hsts_max_age'));
});

it('names production and staging for HSTS', function () {
    expect(config('bms.hsts_environments'))->toBe(['production', 'staging'])
        ->and(config('bms.hsts_max_age'))->toBeGreaterThan(0);
});
