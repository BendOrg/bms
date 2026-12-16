<?php

namespace Modules\Core\Logins;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Mail\ConfirmLoginEmail;
use Modules\Core\Models\Contact;
use Modules\Core\Security\SecurityConfig;

/**
 * A person moving their own log-in to a new email (#155). The move waits until the new address has opened
 * the link mailed to it, so a typo cannot hand the log-in to an address nobody controls, and someone at an
 * unlocked browser cannot move it to their own. Only the latest request of a person counts, for
 * email_change_link_hours. The waiting request lives in the cache, keyed by a hash of the link's token,
 * so the link itself names no address.
 */
class LoginEmailChange
{
    public function __construct(private readonly ChangeLoginEmail $changeEmail) {}

    /** Mails the confirmation link to the new address. The caller has checked the password first. */
    public function request(Contact $person, string $newEmail): void
    {
        $new = Str::lower(trim($newEmail));
        if ($new === Str::lower((string) $person->email)) {
            return;
        }
        if (LoginEmailRule::loginWithEmail($new, $person->id) !== null) {
            throw ValidationException::withMessages(['email' => "Another log-in already uses {$new}."]);
        }

        $hours = SecurityConfig::int('email_change_link_hours');
        $token = Str::random(64);
        $hash = hash('sha256', $token);
        $ttl = now()->addHours($hours);
        Cache::put(self::key($hash), ['contact' => $person->id, 'old' => Str::lower((string) $person->email), 'new' => $new], $ttl);
        // A newer request replaces an older one: its link stops working.
        Cache::put(self::latestKey($person->id), $hash, $ttl);

        AuditTrail::record('core', 'email_change_asked', "{contact:{$person->id}} asked to move their log-in to {new}; it moves once that address confirms.", $person,
            personal: AuditTrail::contactEmailSlot($person, 'new', $new));

        try {
            Mail::to($new)->send(new ConfirmLoginEmail($person->name, route('core.me.email.confirm-form', $token), $hours));
        } catch (\Throwable $e) {
            Cache::forget(self::key($hash));
            AuditTrail::record('core', 'email_confirm_failed', 'The link to confirm {new} could not be sent ('.$e::class.').', $person,
                personal: AuditTrail::contactEmailSlot($person, 'new', $new));

            throw ValidationException::withMessages(['email' => "The mail to {$new} could not be sent. Please check the address and try again later."]);
        }
    }

    /** The new address a valid link of this person's would move the log-in to, or null. */
    public function pendingFor(Contact $person, string $token): ?string
    {
        $hash = hash('sha256', $token);
        $pending = Cache::get(self::key($hash));
        if (! is_array($pending) || ($pending['contact'] ?? null) !== $person->id
            || Cache::get(self::latestKey($person->id)) !== $hash
            // The email changed some other way in between: the link was for the old one.
            || ($pending['old'] ?? null) !== Str::lower((string) $person->email)) {
            return null;
        }

        return (string) $pending['new'];
    }

    /** The new address opened its link: the log-in moves, and the old address is told. False when the link is not good. */
    public function confirm(Contact $person, string $token): bool
    {
        $new = $this->pendingFor($person, $token);
        if ($new === null) {
            return false;
        }
        Cache::forget(self::key(hash('sha256', $token)));
        Cache::forget(self::latestKey($person->id));
        ($this->changeEmail)($person, $new, $person);

        return true;
    }

    private static function key(string $hash): string
    {
        return 'login-email-change|'.$hash;
    }

    private static function latestKey(int $contactId): string
    {
        return 'login-email-change-latest|'.$contactId;
    }
}
