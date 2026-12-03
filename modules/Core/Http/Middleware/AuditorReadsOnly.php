<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Access\AccessLevel;
use Symfony\Component\HttpFoundation\Response;

class AuditorReadsOnly
{
    /** Route names an auditor may still POST to. Log-out only. */
    private const ALLOWED_ROUTES = ['logout'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && ! in_array($request->route()?->getName(), self::ALLOWED_ROUTES, true) && $request->user()?->access_level === AccessLevel::Auditor) {
            abort(403, 'The auditor can read but never change anything.');
        }

        return $next($request);
    }
}
