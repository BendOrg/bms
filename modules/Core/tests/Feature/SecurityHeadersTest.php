<?php

use Illuminate\Support\Facades\Log;
use Modules\Core\Models\Contact;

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

/*
 * Reports of the content security policy (#234). Browsers post what the report-only policy would have blocked
 * to /csp-report, which logs it, so "enforce once nothing is reported" rests on the log, not on someone's console.
 */
it('asks browsers to report violations to the site itself, by both reporting mechanisms', function () {
    $response = $this->get('/login');

    $csp = (string) $response->headers->get('Content-Security-Policy-Report-Only');
    expect($csp)->toContain('report-uri /csp-report')->toContain('report-to csp');
    expect((string) $response->headers->get('Reporting-Endpoints'))->toBe('csp="'.url('/csp-report').'"');
});

it('logs a report-uri report, without the query or a token in the page address', function () {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode(['csp-report' => [
        'document-uri' => 'https://phoenix.example.test/password/set/'.str_repeat('a1', 20).'?email=x@example.test',
        'violated-directive' => 'script-src-elem',
        'effective-directive' => 'script-src-elem',
        'blocked-uri' => 'https://evil.example.test/x.js?secret=1',
        'source-file' => 'https://phoenix.example.test/login',
        'line-number' => 12,
    ]]))->assertNoContent();

    Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context) {
        return $message === 'Content security policy report'
            && $context['page'] === '/password/set/{token}'
            && $context['directive'] === 'script-src-elem'
            && $context['blocked'] === 'https://evil.example.test'
            && ! str_contains(json_encode($context), 'example.test?')
            && ! str_contains(json_encode($context), 'secret');
    })->once();
});

it('logs a report-to report', function () {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/reports+json'], json_encode([[
        'type' => 'csp-violation',
        'body' => ['documentURL' => 'https://phoenix.example.test/me', 'effectiveDirective' => 'style-src-attr', 'blockedURL' => 'inline'],
    ]]))->assertNoContent();

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message, array $context) => $context['page'] === '/me' && $context['directive'] === 'style-src-attr' && $context['blocked'] === 'inline',
    )->once();
});

it('needs no session or CSRF token, sets no cookie, and ignores what is not a report', function () {
    Log::spy();

    $response = $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/json'], 'not json');

    $response->assertNoContent();
    expect($response->headers->getCookies())->toBe([]);
    Log::shouldNotHaveReceived('error');
});

it('limits the reports one address may send a minute', function () {
    config(['bms.csp_reports_per_minute' => 2]);
    $post = fn () => $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode(['csp-report' => ['document-uri' => 'https://x.example.test/', 'effective-directive' => 'img-src', 'blocked-uri' => 'data']]));

    $post()->assertNoContent();
    $post()->assertNoContent();
    $post()->assertStatus(429);
});

/*
 * public/.htaccess sets the same headers for what PHP's web group never answers: static files, Apache's own
 * error pages, the 503 page, /up and unmatched 404s. Its values must be the middleware's.
 */
function htaccessHeaders(): array
{
    $text = (string) file_get_contents(base_path('public/.htaccess'));
    preg_match_all('/^\s*Header always set ([A-Za-z-]+) "((?:[^"\\\\]|\\\\.)*)"/m', $text, $m, PREG_SET_ORDER);

    return collect($m)->mapWithKeys(fn (array $x) => [$x[1] => stripslashes($x[2])])->all();
}

it('sets in public/.htaccess the same security headers, with the same values, as the middleware', function () {
    config(['bms.hsts_environments' => ['testing']]);
    $response = $this->get('/login');
    $apache = htaccessHeaders();

    foreach (['X-Frame-Options', 'Content-Security-Policy', 'X-Content-Type-Options', 'Referrer-Policy', 'Strict-Transport-Security'] as $name) {
        expect($apache)->toHaveKey($name)
            ->and($apache[$name])->toBe($response->headers->get($name), "public/.htaccess and SecurityHeaders disagree on {$name}");
    }
});

it('unsets PHP\'s copy of each header .htaccess sets, so none goes out twice', function () {
    $text = (string) file_get_contents(base_path('public/.htaccess'));

    foreach (array_keys(htaccessHeaders()) as $name) {
        expect($text)->toMatch('/^\s*Header unset '.preg_quote($name, '/').'\s*$/m');
    }
});

it('leaves no copy of a logged-in person\'s page in the browser, and lets the log-in page be kept (#440)', function () {
    expect((string) $this->get('/login')->headers->get('Cache-Control'))->not->toContain('no-store');

    $page = $this->actingAs(Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]))->get('/')->assertOk();
    expect((string) $page->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});
