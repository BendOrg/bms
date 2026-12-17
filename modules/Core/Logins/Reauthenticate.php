<?php

namespace Modules\Core\Logins;

use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Security\LoginThrottle;

/**
 * Asks a logged-in person to prove again who they are before a change that could hand their log-in to someone
 * else: their current password, and the code from their app when they have two-step log-in (#155). An open
 * session alone is not enough, because a browser left unlocked or a stolen session would then be.
 *
 * Wrong tries are counted per person from every address, like a log-in, and pause after the same limit.
 */
class Reauthenticate
{
    public const PASSWORD = 'current_password';

    public const CODE = 'current_code';

    /**
     * Throws a ValidationException on the password or code field when either is missing or wrong.
     *
     * A page that anyone holding a link can open (AdminLoginEmailController, #321) passes $alsoCounts, the
     * log-in's own count, so its tries pause the log-in as wrong log-ins do and the other way round, and
     * $hideTwoStep: a missing code is then asked for only after the right password, and every wrong answer
     * reads the same, so the page does not tell whether the person uses two-step log-in.
     *
     * @param  string  $what  what the person is doing, for the audit entry ("change their log-in email")
     */
    public function check(Contact $person, mixed $password, mixed $code, string $ip, string $what, ?LoginThrottle $alsoCounts = null, bool $hideTwoStep = false): void
    {
        $twoStep = TwoStepLogin::currentFor($person);
        $password = is_string($password) ? $password : '';
        $code = is_string($code) ? trim($code) : '';
        if ($password === '') {
            throw ValidationException::withMessages([self::PASSWORD => 'Type your current password.']);
        }
        if ($twoStep !== null && $code === '' && ! $hideTwoStep) {
            throw ValidationException::withMessages([self::CODE => 'Type the code from your app.']);
        }

        $throttles = [LoginThrottle::reauthenticate($person, $ip)];
        if ($alsoCounts !== null) {
            $throttles[] = $alsoCounts;
        }
        foreach ($throttles as $i => $throttle) {
            if (($paused = $throttle->attempt()) !== null) {
                // A try one count let through is given back when another refuses it.
                foreach (array_slice($throttles, 0, $i) as $counted) {
                    $counted->release();
                }
                throw ValidationException::withMessages([self::PASSWORD => $paused]);
            }
        }

        $hash = $person->getAuthPassword();
        $passwordRight = is_string($hash) && $hash !== '' && Hash::check($password, $hash);
        if ($passwordRight && $twoStep !== null && $code === '') {
            // Only someone with the right password learns that a code is needed; the try does not count.
            foreach ($throttles as $throttle) {
                $throttle->release();
            }
            throw ValidationException::withMessages([self::CODE => 'Type the code from your app.']);
        }
        // The code is checked only after a right password, so a wrong password never uses up a code.
        if (! $passwordRight || ($twoStep !== null && ! $twoStep->acceptCode($code))) {
            AuditTrail::record('core', 'reauth_failed', "{contact:{$person->id}} typed a wrong password or code to {$what}.", $person);
            foreach ($throttles as $throttle) {
                $throttle->fail();
            }

            // One message either way, so a stolen session does not learn that the password was right.
            throw ValidationException::withMessages([self::PASSWORD => $twoStep === null && ! $hideTwoStep
                ? 'That is not your current password.'
                : 'The password or the code is not right.']);
        }
        foreach ($throttles as $throttle) {
            $throttle->clear();
        }
    }
}
