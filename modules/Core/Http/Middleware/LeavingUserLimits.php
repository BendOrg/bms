<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Access\LeavingUserPages;
use Modules\Core\Models\Contact;
use Symfony\Component\HttpFoundation\Response;

/**
 * A leaving user sees only their own details and their own work hours (and, once billing exists, their
 * own bills). Every other page is refused, whatever a module's own gates say. The modules list the pages
 * they open to leaving users in LeavingUserPages, by route, not path, so a new page is closed to them until
 * its module adds it there.
 */
class LeavingUserLimits
{
    public function __construct(private readonly LeavingUserPages $pages) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof Contact && $user->isLeavingUser() && ! $this->pages->allows($request->method(), $request->route()?->uri())) {
            abort(403, 'A leaving user sees only the few pages kept open to them, such as their own details.');
        }

        return $next($request);
    }
}
