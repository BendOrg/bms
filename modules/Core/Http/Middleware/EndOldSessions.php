<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Modules\Core\Security\SecurityConfig;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a log-in's session session_absolute_hours after it began, however busy it stays (#154); the idle
 * limit is Laravel's session lifetime. A log-in stamps its session (CoreServiceProvider listens for it);
 * a session without a stamp, from before this check, is counted from its next request.
 */
class EndOldSessions
{
    public const STARTED = 'auth.started_at';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof Contact || ! $request->hasSession()) {
            return $next($request);
        }
        $session = $request->session();
        $started = $session->get(self::STARTED);
        if (! is_int($started)) {
            $session->put(self::STARTED, now()->getTimestamp());

            return $next($request);
        }
        $hours = SecurityConfig::int('session_absolute_hours');
        if (now()->getTimestamp() - $started < $hours * 3600) {
            return $next($request);
        }

        AuditTrail::record('core', 'logout_forced', "{$user->auditRef()} was logged out because the session was {$hours} hours old.", $user);
        Auth::guard()->logout();
        $session->invalidate();
        $session->regenerateToken();
        $message = "You were logged in for {$hours} hours, so please log in again.";

        // An htmx request must not swap the log-in page into a fragment: the browser loads it itself (#213).
        if ($request->header('HX-Request') === 'true') {
            $session->flash('errors', (new ViewErrorBag)->put('default', new MessageBag(['email' => $message])));

            return response()->noContent()->header('HX-Redirect', route('core.login', [], false));
        }

        return redirect()->route('core.login')->withErrors(['email' => $message]);
    }
}
