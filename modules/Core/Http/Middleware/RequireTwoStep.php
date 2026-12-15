<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\Contact;
use Modules\Core\TwoStep\TwoStepRule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anyone who must use two-step log-in but has not set it up sees the set-up page on every request, whatever
 * they ask for. Set-up itself and logging out stay open. The rule is read on each request, so a person who
 * joins an officer group mid-session is sent on their next click.
 */
class RequireTwoStep
{
    public function __construct(private readonly TwoStepRule $rule) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof Contact
            && ! $request->is('me/two-step', 'me/two-step/*', 'logout')
            && $this->rule->mustSetUp($user)) {
            // An htmx request must not swap a whole page into a fragment: tell the browser to go instead.
            if ($request->header('HX-Request') === 'true') {
                return response()->noContent()->header('HX-Redirect', '/me/two-step');
            }

            return redirect('/me/two-step');
        }

        return $next($request);
    }
}
