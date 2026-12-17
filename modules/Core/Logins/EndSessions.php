<?php

namespace Modules\Core\Logins;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Core\Security\KnownBrowser;

/**
 * Ends a person's open sessions: their rows in `sessions` go, so every browser signed in as them must log
 * in again (#154). Contact calls it when the password is set, the log-in kind changes, the log-in is
 * switched off or on, or the email changes; ResetTwoStep calls it after a reset. Every known browser of the
 * person (KnownBrowser) is forgotten with them. Someone who changes their
 * own details while signed in keeps the session they did it from.
 */
class EndSessions
{
    /** The contact's columns whose change ends their sessions. */
    public const COLUMNS = ['password_set_at', 'login', 'active', 'email', 'login_email'];

    /** Deletes the contact's sessions but $keepSessionId; returns how many went. */
    public static function for(Contact $person, ?string $keepSessionId = null): int
    {
        // The browsers it knew may no longer pass a pause of the log-in (#320).
        KnownBrowser::forget((int) $person->id);

        return DB::table('sessions')
            ->where('user_id', $person->id)
            ->when($keepSessionId !== null, fn ($q) => $q->where('id', '!=', $keepSessionId))
            ->delete();
    }

    /** Ends the contact's sessions, keeping the current one when the contact is the one signed in. */
    public static function forChangeTo(Contact $person): int
    {
        return self::for($person, self::ownSessionId($person));
    }

    private static function ownSessionId(Contact $person): ?string
    {
        $signedIn = Auth::id();
        if ($signedIn === null || (int) $signedIn !== $person->id) {
            return null;
        }
        $request = request();

        return $request->hasSession() ? $request->session()->getId() : null;
    }
}
