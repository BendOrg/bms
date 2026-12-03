<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Access\AccessLevel;
use Symfony\Component\HttpFoundation\Response;

class AuditorReadsOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && $request->user()?->access_level === AccessLevel::Auditor) {
            abort(403, 'The auditor can read but never change anything.');
        }

        return $next($request);
    }
}
