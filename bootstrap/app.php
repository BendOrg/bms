<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The modules add their own web middleware from their service providers (Core: SecurityHeaders,
        // EnsureActive, RequireTwoStep, LeavingUserLimits; Register: WelcomeFirst), so this file names none.
        // Answer only to the host name in APP_URL, so a forged Host header cannot reach the links BMS builds
        // from the request (#246). Laravel skips the check in the local environment and in tests. The
        // proxies to believe come from config/trustedproxy.php, which trusts none unless .env names them.
        $middleware->trustHosts(subdomains: false);
        // Route names carry their module's code (#223), so the log-in page is core.login, not Laravel's 'login'.
        $middleware->redirectGuestsTo(fn () => route('core.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // A failed query's message holds its values, which may be a person's data (a removal, a name being
        // saved). The log gets the query without them, so a removed person does not live on in it (#76).
        $exceptions->report(function (QueryException $e) {
            Log::error('A database query failed', [
                'class' => $e::class,
                'code' => $e->getCode(),
                'sql' => $e->getSql(),
                'at' => $e->getFile().':'.$e->getLine(),
            ]);

            return false;
        });
        // An htmx request whose session ended (log-in timed out, or the page's token expired) must not swap the
        // log-in page or an error page into a fragment: an empty answer with HX-Redirect sends the browser
        // to the page itself (#213). RequireTwoStep and EnsureActive answer htmx the same way.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->header('HX-Request') === 'true') {
                return response()->noContent()->header('HX-Redirect', $e->redirectTo($request) ?? route('core.login', [], false));
            }
        });
        // Laravel turns a token mismatch into a 419 HttpException before the render callbacks run.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 419 && $e->getPrevious() instanceof TokenMismatchException
                && $request->header('HX-Request') === 'true') {
                // Reload the page the browser is on, for a fresh token; only its path, never another site.
                $url = (string) $request->header('HX-Current-URL');
                $path = parse_url($url, PHP_URL_PATH);
                $query = parse_url($url, PHP_URL_QUERY);
                $back = is_string($path) && preg_match('#^/(?![/\\\\])#', $path) === 1
                    ? $path.(is_string($query) ? '?'.$query : '') : '/';

                return response()->noContent()->header('HX-Redirect', $back);
            }
        });
        // Exceptions that stop a page with a message (a missing policy setting and the like) are rendered by
        // Core's StopPages, which each module tells about its own.
    })->create();
