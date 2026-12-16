<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\TwoStep\TwoStepRule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anyone who must use two-step log-in but has not set it up sees the set-up page on every request, whatever
 * they ask for. Set-up itself and logging out stay open. The rule is read on each request, so a person who
 * joins an officer group mid-session is sent on their next click.
 *
 * A person who has two-step log-in may only use a session that passed the second step for their current
 * record. Any other session is logged out: one that logged in with the password before they set it up
 * (here or elsewhere), and one that passed the step for a record that has since been reset.
 */
class RequireTwoStep
{
    /** The session key that holds the id of the two-step log-in this session passed. */
    public const VERIFIED = 'two_step.verified';

    public function __construct(private readonly TwoStepRule $rule) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof Contact && ($login = TwoStepLogin::currentFor($user)) !== null) {
            if ($request->session()->get(self::VERIFIED) !== $login->getKey()) {
                return $this->logOut($request, $user);
            }

            return $next($request);
        }

        if ($user instanceof Contact
            && ! $request->is('me/two-step', 'me/two-step/*', 'logout')
            && $this->rule->mustSetUp($user)) {
            // An htmx request must not swap a whole page into a fragment: tell the browser to go instead.
            if ($request->header('HX-Request') === 'true') {
                return response()->noContent()->header('HX-Redirect', route('core.me.two-step', [], false));
            }

            return redirect()->route('core.me.two-step');
        }

        return $next($request);
    }

    private function logOut(Request $request, Contact $user): Response
    {
        AuditTrail::record('core', 'logout_forced', "{$user->auditRef()} was logged out because the session had not passed two-step log-in.", $user);
        Auth::guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $errors = ['email' => 'Please log in again.'];
        if ($request->header('HX-Request') === 'true') {
            // The browser loads the log-in page itself, so the message waits in the session for it.
            $request->session()->flash('errors', (new ViewErrorBag)->put('default', new MessageBag($errors)));

            return response()->noContent()->header('HX-Redirect', route('core.login', [], false));
        }

        return redirect()->route('core.login')->withErrors($errors);
    }
}
