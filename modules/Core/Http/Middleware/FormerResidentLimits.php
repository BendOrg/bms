<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\Contact;
use Symfony\Component\HttpFoundation\Response;

/**
 * A former resident sees only their own details and their own work hours (and, once billing exists, their
 * own bills). Every other page is refused, whatever a module's own gates say. The list names routes, not
 * paths, so a new page is closed to them until someone adds it here.
 */
class FormerResidentLimits
{
    /** Method and route URI pairs a former resident may reach. HEAD counts as GET. */
    private const ALLOWED = [
        ['GET', '/'],
        ['GET', 'me'],
        ['PATCH', 'me'],
        ['POST', 'me/confirm'],
        ['POST', 'me/correction'],
        ['GET', 'work-hours'],
        ['GET', 'login'],
        ['POST', 'login'],
        ['POST', 'logout'],
        ['GET', 'password/set/{token}'],
        ['POST', 'password/set'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof Contact && $user->isFormerResident() && ! $this->allowed($request)) {
            abort(403, 'A former resident sees only their own details and work hours.');
        }

        return $next($request);
    }

    private function allowed(Request $request): bool
    {
        $method = $request->method() === 'HEAD' ? 'GET' : $request->method();
        $uri = $request->route()?->uri();

        return in_array([$method, $uri], self::ALLOWED, true);
    }
}
