<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/test-visitor-address', fn (Request $request) => $request->ip());
});

function loadTrustedProxyConfig(?string $value): array
{
    $before = $_SERVER['TRUSTED_PROXIES'] ?? null;
    if ($value === null) {
        unset($_SERVER['TRUSTED_PROXIES']);
    } else {
        $_SERVER['TRUSTED_PROXIES'] = $value;
    }
    try {
        return require config_path('trustedproxy.php');
    } finally {
        if ($before === null) {
            unset($_SERVER['TRUSTED_PROXIES']);
        } else {
            $_SERVER['TRUSTED_PROXIES'] = $before;
        }
    }
}

it('trusts no proxy by default, so a forwarded header cannot change the address', function () {
    expect(loadTrustedProxyConfig(null)['proxies'])->toBe([]);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->withHeader('X-Forwarded-For', '203.0.113.5')
        ->get('/test-visitor-address')
        ->assertSeeText('10.0.0.1');
});

it('takes the visitor address from a proxy named in TRUSTED_PROXIES', function () {
    config(['trustedproxy.proxies' => loadTrustedProxyConfig(' 10.0.0.1 , 192.0.2.0/24')['proxies']]);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->withHeader('X-Forwarded-For', '203.0.113.5')
        ->get('/test-visitor-address')
        ->assertSeeText('203.0.113.5');

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.77'])
        ->withHeader('X-Forwarded-For', '203.0.113.6')
        ->get('/test-visitor-address')
        ->assertSeeText('203.0.113.6');
});

it('ignores the forwarded header from an address that is not a trusted proxy', function () {
    config(['trustedproxy.proxies' => ['10.0.0.1']]);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
        ->withHeader('X-Forwarded-For', '203.0.113.5')
        ->get('/test-visitor-address')
        ->assertSeeText('198.51.100.9');
});

it('ignores a wildcard, which would let anyone choose their address', function () {
    expect(loadTrustedProxyConfig('*')['proxies'])->toBe([])
        ->and(loadTrustedProxyConfig('**, REMOTE_ADDR, 10.0.0.1')['proxies'])->toBe(['10.0.0.1']);
});

it('answers only to the host name in APP_URL', function () {
    config(['app.url' => 'https://phoenix.bend.org.au']);

    expect(app(Kernel::class)->hasMiddleware(TrustHosts::class))->toBeTrue()
        ->and(app(TrustHosts::class)->hosts())->toBe(['^phoenix\.bend\.org\.au$']);
});
