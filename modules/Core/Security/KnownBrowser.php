<?php

namespace Modules\Core\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;

/**
 * Browsers a log-in has finished logging in from (#320). While a log-in is paused after too many wrong
 * passwords from everywhere (LoginThrottle::account), the right password from such a browser is still
 * checked, so nobody can keep a resident out by guessing at their account; everyone else waits out the
 * pause. Wrong passwords from known browsers count too, against a smaller limit of their own
 * (LoginThrottle::knownBrowsers), so the cookie never opens an uncounted way to guess.
 *
 * The cookie holds, for each of the latest few log-ins, the contact's id and an HMAC of that id, the
 * log-in's password hash and a random value kept for the contact on the server. It cannot be made up,
 * moved to another log-in or outlive a new password, and forget() (called whenever the person's sessions
 * end: a password set, a log-in switched off or changed, a two-step reset) makes every one of them stale.
 * A lost cache does the same, which only means waiting out a pause.
 */
final class KnownBrowser
{
    public const COOKIE = 'bms_known_logins';

    /** How many log-ins one browser remembers: a shared computer at home. */
    private const KEEP = 5;

    public static function has(Request $request, Contact $contact): bool
    {
        $id = (int) $contact->getKey();
        $epoch = Cache::get(self::epochKey($id));
        if (! is_string($epoch)) {
            return false;
        }
        $mac = self::entries($request)[$id] ?? null;

        return $mac !== null && hash_equals(self::mac($contact, $epoch), $mac);
    }

    /** Remembers this browser for the log-in, for login_known_browser_days. */
    public static function remember(Request $request, Contact $contact): void
    {
        $id = (int) $contact->getKey();
        $days = SecurityConfig::int('login_known_browser_days');
        $epoch = Cache::get(self::epochKey($id));
        if (! is_string($epoch)) {
            $epoch = Str::random(40);
            Cache::put(self::epochKey($id), $epoch, now()->addDays($days));
        }
        $entries = [$id => self::mac($contact, $epoch)] + self::entries($request);
        $value = implode(',', array_map(fn ($key, $mac) => "{$key}.{$mac}", array_keys($entries), $entries));
        $value = implode(',', array_slice(explode(',', $value), 0, self::KEEP));

        Cookie::queue(Cookie::make(self::COOKIE, $value, $days * 24 * 60, httpOnly: true, sameSite: 'lax'));
    }

    /** Makes every known browser of the person stale. */
    public static function forget(int $contactId): void
    {
        Cache::forget(self::epochKey($contactId));
    }

    private static function mac(Contact $contact, string $epoch): string
    {
        $password = $contact->getAuthPassword();

        return hash_hmac('sha256', $contact->getKey().'|'.$epoch.'|'.(is_string($password) ? $password : ''), (string) config('app.key'));
    }

    /** @return array<int, string> contact id => HMAC */
    private static function entries(Request $request): array
    {
        $value = $request->cookie(self::COOKIE);
        if (! is_string($value) || preg_match('/^\d+\.[0-9a-f]{64}(,\d+\.[0-9a-f]{64})*$/', $value) !== 1) {
            return [];
        }
        $entries = [];
        foreach (explode(',', $value) as $entry) {
            [$id, $mac] = explode('.', $entry, 2);
            $entries[(int) $id] ??= $mac;
        }

        return $entries;
    }

    private static function epochKey(int $contactId): string
    {
        return 'known-browser-epoch|'.$contactId;
    }
}
