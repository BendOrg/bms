<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Security\IpGuard;
use Symfony\Component\HttpFoundation\Response;

/** Keeps a blocked address off the log-in and password pages until its block ends or is lifted. */
class RefuseBlockedIp
{
    public function __construct(private IpGuard $guard) {}

    public function handle(Request $request, Closure $next): Response
    {
        $block = $this->guard->blockFor((string) $request->ip());
        if ($block !== null) {
            return response()->view('core::auth.blocked', ['until' => $block->blocked_until], 403);
        }

        return $next($request);
    }
}
