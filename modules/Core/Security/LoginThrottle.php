<?php

namespace Modules\Core\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;

/**
 * The pause after too many wrong tries (a password, a two-step code or a recovery code). One throttle
 * counts the tries of one subject; it is made with logIn(), secondStep(), newRecoveryCodes() or reauthenticate().
 *
 * A try is counted before its secret is checked, so tries sent at the same moment cannot get past the
 * limit while none of them has failed yet. A wrong try keeps its count, a right password that still
 * needs its second step gives its count back (earlier wrong tries stay counted), and a finished log-in
 * clears the count. The 5th wrong try sets a separate lock, so the pause runs 15 minutes from it.
 */
final class LoginThrottle
{
    /** The count this throttle's try got, once attempt() let it through. */
    private ?int $count = null;

    private function __construct(
        private readonly string $key,
        private readonly string $email,
        private readonly string $ip,
        private readonly ?int $contactId,
        private readonly bool $auditPause,
        private readonly bool $tellsIpGuard = true,
    ) {}

    /** Log-in tries for an email from one address: today's key "email|ip". */
    public static function logIn(string $email, string $ip): self
    {
        $email = Str::lower($email);

        return new self($email.'|'.$ip, $email, $ip, null, true);
    }

    /**
     * Codes typed at the second step of a log-in, counted per contact from every address. A password gives
     * a pending step to whoever typed it, so without this count each address would get its own five
     * guesses. The same try is also counted by logIn() for the email and address, which tells the IP
     * guard; this throttle does not, so a wrong code counts once towards an IP block.
     */
    public static function secondStep(Contact $contact): self
    {
        return new self('two-step|'.$contact->getKey(), (string) $contact->email, '', (int) $contact->getKey(), true, false);
    }

    /**
     * Codes typed by a logged-in person to make new recovery codes: one count per contact from every
     * address, as before, because only a session that is already logged in reaches it.
     */
    public static function newRecoveryCodes(Contact $contact, string $ip): self
    {
        return new self('two-step-renew|'.$contact->getKey(), (string) $contact->email, $ip, (int) $contact->getKey(), false);
    }

    /**
     * The current password (and code) a logged-in person types again before changing their log-in email or
     * setting up two-step log-in (#155): one count per contact from every address. A pause is audited, and
     * each wrong try tells the IP guard, as a wrong log-in does.
     */
    public static function reauthenticate(Contact $contact, string $ip): self
    {
        return new self('reauth|'.$contact->getKey(), (string) $contact->email, $ip, (int) $contact->getKey(), true);
    }

    /**
     * Counts this try. Returns null when it may go on to check its secret, or the message to show when
     * the subject is paused (writing login_paused once per pause).
     */
    public function attempt(): ?string
    {
        $max = SecurityConfig::int('login_max_attempts');

        if (RateLimiter::tooManyAttempts($this->lock(), 1)) {
            return $this->refuse(RateLimiter::availableIn($this->lock()));
        }

        // Atomic: of tries sent at once, each gets its own count, and those past the limit stop here.
        $count = RateLimiter::increment($this->key, $this->decay());
        if ($count > $max) {
            return $this->refuse(RateLimiter::availableIn($this->key));
        }
        $this->count = $count;

        return null;
    }

    /** The secret was wrong: the try stays counted, the limit sets the pause, and the address is told. */
    public function fail(): void
    {
        if ($this->count !== null && $this->count >= SecurityConfig::int('login_max_attempts')) {
            RateLimiter::hit($this->lock(), $this->decay());
        }
        $this->count = null;
        if ($this->tellsIpGuard) {
            app(IpGuard::class)->recordFailure($this->ip);
        }
    }

    /** The password was right but the second step is still to come: this try does not count. */
    public function release(): void
    {
        if ($this->count !== null && RateLimiter::decrement($this->key, $this->decay()) < 0) {
            // The count ran out in between; nothing is left to give back.
            RateLimiter::clear($this->key);
        }
        $this->count = null;
    }

    /** The log-in is finished: the count and any pause end. */
    public function clear(): void
    {
        RateLimiter::clear($this->key);
        RateLimiter::clear($this->lock());
        $this->count = null;
    }

    public static function pausedMessage(): string
    {
        $minutes = SecurityConfig::int('login_lockout_minutes');

        return "Too many wrong tries. Please wait {$minutes} minutes and try again.";
    }

    private function refuse(int $seconds): string
    {
        if ($this->auditPause && Cache::add('paused-audited|'.$this->key, true, max(1, $seconds))) {
            AuditTrail::record('core', 'login_paused', 'Log-in paused for {email}: too many wrong tries.',
                personal: AuditTrail::emailSlot($this->email, $this->contactId));
        }

        return self::pausedMessage();
    }

    private function lock(): string
    {
        return 'lock|'.$this->key;
    }

    private function decay(): int
    {
        return SecurityConfig::int('login_lockout_minutes') * 60;
    }
}
