<?php

namespace Modules\Register\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Symfony\Component\HttpFoundation\Response;

/**
 * The owner's routes on /my-lots/{lot} (#188). The route binds the lot, withdrawn ones included, and
 * `can:manage-tenancies-on,lot` checks the owner's right to it first; this then asks for a current lot
 * (else 404) and a contact's log-in (else 403), as each action used to on its own.
 */
class LotOwnerControls
{
    public function handle(Request $request, Closure $next): Response
    {
        $lot = $request->route('lot');
        abort_unless($lot instanceof Lot && Lot::current()->whereKey($lot->id)->exists(), 404);
        abort_unless($request->user() instanceof Contact, 403);

        return $next($request);
    }

    /** The owner acting: the log-in, which handle() has checked is a contact. */
    public static function owner(): Contact
    {
        $user = auth()->user();
        abort_unless($user instanceof Contact, 403);

        return $user;
    }
}
