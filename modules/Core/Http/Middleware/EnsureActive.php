<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Symfony\Component\HttpFoundation\Response;

/** A user whose log-in is switched off, withdrawn or taken away (kind None) is logged out on their next request. */
class EnsureActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof Contact && (! $user->active || $user->withdrawn_at !== null || ! $user->hasLogin())) {
            $reason = match (true) {
                $user->withdrawn_at !== null => 'withdrawn',
                ! $user->hasLogin() => 'taken away',
                default => 'switched off',
            };
            AuditTrail::record('core', 'logout_forced', "{$user->auditRef()} was logged out because the log-in is {$reason}.", $user);
            Auth::guard()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $message = $user->withdrawn_at === null && ! $user->hasLogin()
                ? 'This contact has no log-in.'
                : 'This log-in has been switched off. Please ask a system admin.';

            // An htmx request must not swap the log-in page into a fragment: the browser loads it itself (#213).
            if ($request->header('HX-Request') === 'true') {
                $request->session()->flash('errors', (new ViewErrorBag)->put('default', new MessageBag(['email' => $message])));

                return response()->noContent()->header('HX-Redirect', route('core.login', [], false));
            }

            return redirect()->route('core.login')->withErrors(['email' => $message]);
        }

        return $next($request);
    }
}
