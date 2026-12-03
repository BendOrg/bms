<?php

namespace Modules\Register\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Access\AccessLevel;
use Modules\Register\Models\Person;
use Symfony\Component\HttpFoundation\Response;

/** Someone linked to a person who has not yet checked their details sees the welcome first. */
class WelcomeFirst
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null
            && $request->isMethod('GET')
            && $user->access_level !== AccessLevel::Auditor
            && ! $request->is('me', 'me/*', 'logout', 'password', 'password/*')
            && self::mustWelcome($user->id)) {
            // An htmx request must not swap a whole page into a fragment: tell the browser to go instead.
            if ($request->header('HX-Request') === 'true') {
                return response()->noContent()->header('HX-Redirect', '/me');
            }

            return redirect('/me');
        }

        return $next($request);
    }

    /** A person someone else looks after is not asked to confirm. */
    public static function mustWelcome(int $userId): bool
    {
        return Person::current()->where('user_id', $userId)
            ->whereNull('details_confirmed_at')->whereNull('carer_person_id')->exists();
    }
}
