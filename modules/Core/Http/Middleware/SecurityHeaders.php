<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Modules\Core\Pages\BendCalendar;
use Modules\Core\Security\SecurityConfig;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every web page (#234). Framing is refused outright. The content security policy
 * is sent report-only for now: the browser blocks nothing, and posts what it would block to /csp-report,
 * which logs it (CspReportController). Enforce it once the log has shown no report from our own pages for
 * a few weeks of normal use (docs/operations.md, "HTTPS and security headers").
 *
 * public/.htaccess sets the frame, sniffing, referrer and HSTS headers too, for what never reaches the web
 * group (static files, Apache's error pages, the 503 page, /up). Keep the two in step; SecurityHeadersTest
 * compares them.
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
        $headers->set('Content-Security-Policy-Report-Only', $this->policy($nonce, $request->routeIs('core.calendar') ? BendCalendar::origin() : null));
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'same-origin');
        $headers->set('Reporting-Endpoints', 'csp="'.route('core.csp-report').'"');

        // A page made for somebody logged in is theirs alone: no copy stays behind on a shared computer, where
        // the Back button would show it after they log out (#440).
        if ($request->user() !== null && ! $headers->hasCacheControlDirective('no-store')) {
            $headers->set('Cache-Control', 'no-store, private');
        }

        if (app()->environment((array) config('bms.hsts_environments'))) {
            $headers->set('Strict-Transport-Security', 'max-age='.SecurityConfig::int('hsts_max_age'));
        }

        return $response;
    }

    /** @param  ?string  $frame  another site this page may show in a frame, besides Turnstile */
    private function policy(string $nonce, ?string $frame): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' ".self::TURNSTILE,
            "style-src 'self' 'nonce-{$nonce}'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self' ".self::TURNSTILE,
            'frame-src '.self::TURNSTILE.($frame === null ? '' : " {$frame}"),
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
            'report-uri '.route('core.csp-report', [], false),
            'report-to csp',
        ]);
    }
}
