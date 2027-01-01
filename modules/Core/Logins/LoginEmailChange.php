<?php

namespace Modules\Core\Logins;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Mail\ConfirmAdminLoginEmail;
use Modules\Core\Mail\ConfirmLoginEmail;
use Modules\Core\Mail\LoginEmailChangeAsked;
use Modules\Core\Models\Contact;
use Modules\Core\Security\SecurityConfig;

/**
 * A person moving their own log-in to a new email (#155). The move waits until the new address has opened
 * the link mailed to it, so a typo cannot hand the log-in to an address nobody controls, and someone at an
 * unlocked browser cannot move it to their own. Only the latest request of a person counts, for
 * email_change_link_hours. The waiting request lives in the cache, keyed by a hash of the link's token,
 * so the link itself names no address.
 *
 * A system admin may ask for the move for someone else, with a reason (#313, #316). That request waits
 * in the same place, so a newer request of either kind replaces the older one. Its link opens without a
 * log-in and moves the log-in only once the person types their password (and two-step code) on it; a link
 * of one kind never works on the other kind's page.
 */
class LoginEmailChange
{
    public const SELF = 'self';

    public const ADMIN = 'admin';

    /** True when the last admin request's link could not be mailed; set after the commit. */
    public bool $linkFailed = false;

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
        Cache::put(self::key($hash), ['kind' => self::SELF, 'contact' => $person->id, 'old' => Str::lower((string) $person->email), 'new' => $new], $ttl);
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
        $pending = $this->waiting($token, self::SELF);
        if ($pending === null || $pending['contact'] !== $person->id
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
        $this->changeEmail->confirmedByPerson($person, $new);

        return true;
    }

    /**
     * A system admin asks to move someone else's log-in to $newEmail (#316). Nothing moves yet: the request is
     * audited with the reason, and after the commit the new address gets the link and the old one a notice,
     * both with the reason. The caller has checked that the admin may.
     */
    public function requestByAdmin(Contact $person, string $newEmail, Contact $admin, string $reason): void
    {
        $this->linkFailed = false;
        $reason = trim($reason);
        if (! $admin->actsAsSystemAdmin() || $admin->is($person) || $reason === '') {
            throw new InvalidArgumentException('Only a system admin asks to move someone else\'s log-in email this way, with a reason.');
        }
        $new = Str::lower(trim($newEmail));
        $old = Str::lower((string) $person->email);
        if ($new === $old) {
            return;
        }
        if (LoginEmailRule::loginWithEmail($new, $person->id) !== null) {
            throw ValidationException::withMessages(['email' => "Another log-in already uses {$new}."]);
        }

        $hours = SecurityConfig::int('email_change_link_hours');
        $token = Str::random(64);
        $hash = hash('sha256', $token);
        $askedAt = now()->getTimestamp();

        AuditTrail::record('core', 'email_change_asked',
            "{$admin->auditRef()} asked, as system admin, to move {$person->auditRef()}'s log-in email to {new}; it moves once they confirm it there: {reason}",
            $person, ['email' => '{old}'], ['email' => '{new}', 'reason' => '{reason}'],
            AuditTrail::contactEmailSlot($person, 'old', $old) + AuditTrail::contactEmailSlot($person, 'new', $new)
            // Typed text, kept in a slot of the person's so it is wiped with them.
            + ['reason' => ['contact' => (int) $person->id, 'value' => AuditTrail::freeText($reason)]]);

        // The request waits only once its audit entry has committed: a change that rolls back leaves no link
        // working and replaces no older one (#321).
        DB::afterCommit(function () use ($person, $admin, $old, $new, $reason, $hours, $token, $hash, $askedAt) {
            $ttl = now()->addHours($hours);
            Cache::put(self::key($hash), [
                'kind' => self::ADMIN, 'contact' => $person->id, 'old' => $old, 'new' => $new,
                'admin' => $admin->id, 'reason' => $reason, 'asked_at' => $askedAt,
            ], $ttl);
            Cache::put(self::latestKey($person->id), $hash, $ttl);
            $name = (string) $person->getAttribute('name');
            try {
                Mail::to($new)->send(new ConfirmAdminLoginEmail($name, route('core.login-email.confirm-form', $token), $hours, $reason));
            } catch (\Throwable $e) {
                Cache::forget(self::key($hash));
                AuditTrail::record('core', 'email_confirm_failed', 'The link to confirm {new} could not be sent ('.$e::class.').', $person,
                    personal: AuditTrail::contactEmailSlot($person, 'new', $new));
                $this->linkFailed = true;

                return;
            }
            try {
                Mail::to($old)->send(new LoginEmailChangeAsked($name, $new, $reason, $hours));
            } catch (\Throwable $e) {
                AuditTrail::record('core', 'email_notice_failed', 'Email-change notice to {old} failed ('.$e::class.').', $person,
                    personal: AuditTrail::contactEmailSlot($person, 'old', $old));
            }
        });
    }

    /**
     * The person a valid link of a system admin's request belongs to, with the new address; null when the link
     * is unknown, replaced, past its hours, the log-in no longer works or has moved since, or the one who
     * asked is no longer a working system admin.
     *
     * @return array{person: Contact, new: string, reason: string, admin: int}|null
     */
    public function adminRequestFor(string $token): ?array
    {
        $pending = $this->waiting($token, self::ADMIN);
        if ($pending === null) {
            return null;
        }
        $person = WorkingLogin::query()->find($pending['contact']);
        if (! $person instanceof Contact || $pending['old'] !== Str::lower((string) $person->email)) {
            return null;
        }
        // The one who asked must still be a working system admin when the person confirms (#321).
        $admin = WorkingLogin::query()->find($pending['admin'] ?? null);
        if (! $admin instanceof Contact || ! $admin->isSystemAdmin()) {
            return null;
        }

        return ['person' => $person, 'new' => (string) $pending['new'], 'reason' => (string) $pending['reason'], 'admin' => (int) $pending['admin']];
    }

    /**
     * The person typed their password (and code) on the link of a system admin's request: the log-in moves.
     * False when the link is not good (any more). The caller has checked the password first.
     */
    public function confirmAdminRequest(string $token): bool
    {
        $request = $this->adminRequestFor($token);
        if ($request === null) {
            return false;
        }
        $person = $request['person'];
        Cache::forget(self::key(hash('sha256', $token)));
        Cache::forget(self::latestKey($person->id));
        $this->changeEmail->confirmedAdminRequest($person, $request['new'], $request['admin'], $request['reason']);

        return true;
    }

    /**
     * The system admin's request waiting for this person's confirmation, for their contact page.
     *
     * @return array{new: string, asked_at: CarbonImmutable}|null
     */
    public function waitingAdminRequest(Contact $person): ?array
    {
        $hash = Cache::get(self::latestKey($person->id));
        $pending = is_string($hash) ? Cache::get(self::key($hash)) : null;
        if (! is_array($pending) || ($pending['kind'] ?? null) !== self::ADMIN || ($pending['contact'] ?? null) !== $person->id
            || ($pending['old'] ?? null) !== Str::lower((string) $person->email)) {
            return null;
        }

        return ['new' => (string) $pending['new'], 'asked_at' => CarbonImmutable::createFromTimestamp((int) $pending['asked_at'])];
    }

    /**
     * The request a link stands for, when it is of $kind and still its person's latest.
     *
     * @return array<string, mixed>|null
     */
    private function waiting(string $token, string $kind): ?array
    {
        $hash = hash('sha256', $token);
        $pending = Cache::get(self::key($hash));
        // A request from before #316 has no kind: it was the person's own.
        if (! is_array($pending) || ($pending['kind'] ?? self::SELF) !== $kind || ! is_int($pending['contact'] ?? null)
            || Cache::get(self::latestKey($pending['contact'])) !== $hash) {
            return null;
        }

        return $pending;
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
