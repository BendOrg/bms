<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Modules\Core\Security\SecurityConfig;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every web page (#234). Framing is refused outright. The content security policy
 * is sent report-only for now: the browser reports what it would block, in its console, and blocks
 * nothing. Once the pages are clean, send it as Content-Security-Policy instead.
 */
class SecurityHeaders
{
    private const TURNSTILE = 'https://challenges.cloudflare.com';

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $headers = $response->headers;
        $headers->set('X-Frame-Options', 'DENY');
        // frame-ancestors is ignored in a report-only policy, so it goes out enforced on its own.
        $headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $headers->set('Content-Security-Policy-Report-Only', $this->policy($nonce));
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'same-origin');

        if (app()->environment((array) config('bms.hsts_environments'))) {
            $headers->set('Strict-Transport-Security', 'max-age='.SecurityConfig::int('hsts_max_age'));
        }

        return $response;
    }

    private function policy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' ".self::TURNSTILE,
            "style-src 'self' 'nonce-{$nonce}'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self' ".self::TURNSTILE,
            'frame-src '.self::TURNSTILE,
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]);
    }
}
