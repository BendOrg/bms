<?php

namespace Modules\Register\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\Contact;
use Modules\Register\Http\Controllers\MyDetailsController;
use Modules\Register\Models\CarerLink;
use Symfony\Component\HttpFoundation\Response;

/** Someone who has not yet checked their details sees the welcome first, unless they cannot change them. */
class WelcomeFirst
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null
            && $request->isMethod('GET')
            && ! MyDetailsController::readOnly($user)
            && ! $request->is('me', 'me/*', 'logout', 'password', 'password/*')
            && self::mustWelcome($user->id)) {
            // An htmx request must not swap a whole page into a fragment: tell the browser to go instead.
            if ($request->header('HX-Request') === 'true') {
                return response()->noContent()->header('HX-Redirect', route('register.me', [], false));
            }

            return redirect()->route('register.me');
        }

        return $next($request);
    }

    /** A person someone else looks after is not asked to confirm. */
    public static function mustWelcome(int $userId): bool
    {
        return Contact::current()->whereKey($userId)
            ->whereNull('details_confirmed_at')
            ->whereNotIn('id', CarerLink::query()->inForce()->select('contact_id'))->exists();
    }
}
