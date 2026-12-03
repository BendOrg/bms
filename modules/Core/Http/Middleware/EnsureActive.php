<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Audit\AuditTrail;
use Symfony\Component\HttpFoundation\Response;

/** A user whose log-in is switched off or withdrawn is logged out on their next request. */
class EnsureActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && (! $user->active || $user->withdrawn_at !== null)) {
            $reason = $user->withdrawn_at !== null ? 'withdrawn' : 'switched off';
            AuditTrail::record('core', 'logout_forced', "{$user->name} was logged out because the log-in is {$reason}.", $user);
            Auth::guard()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->withErrors(['email' => 'This log-in has been switched off. Please ask the secretary.']);
        }

        return $next($request);
    }
}
