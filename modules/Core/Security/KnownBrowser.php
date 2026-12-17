<?php

namespace Modules\Core\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Modules\Core\Models\Contact;

/**
 * Browsers a log-in has finished logging in from (#320). While a log-in is paused after too many wrong
 * passwords from everywhere (LoginThrottle::account), the right password from such a browser still gets in,
 * so nobody can keep a resident out by guessing at their account; everyone else waits out the pause. The
 * cookie is encrypted and signed like every cookie of the site, so it cannot be made up or moved to another
 * log-in, and it holds only the ids of the log-ins it stands for, the latest few.
 */
final class KnownBrowser
{
    public const COOKIE = 'bms_known_logins';

    /** How many log-ins one browser remembers: a shared computer at home. */
    private const KEEP = 5;

    public static function has(Request $request, Contact $contact): bool
    {
        return in_array((int) $contact->getKey(), self::ids($request), true);
    }

    /** Remembers this browser for the log-in, for login_known_browser_days. */
    public static function remember(Request $request, Contact $contact): void
    {
        $id = (int) $contact->getKey();
        $ids = array_slice([$id, ...array_values(array_diff(self::ids($request), [$id]))], 0, self::KEEP);
        $minutes = SecurityConfig::int('login_known_browser_days') * 24 * 60;

        Cookie::queue(Cookie::make(self::COOKIE, implode(',', $ids), $minutes, httpOnly: true, sameSite: 'lax'));
    }

    /** @return list<int> */
    private static function ids(Request $request): array
    {
        $value = $request->cookie(self::COOKIE);
        if (! is_string($value) || preg_match('/^\d+(,\d+)*$/', $value) !== 1) {
            return [];
        }

        return array_map('intval', explode(',', $value));
    }
}
