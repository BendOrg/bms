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
     * @param  string  $what  what the person is doing, for the audit entry ("change their log-in email")
     */
    public function check(Contact $person, mixed $password, mixed $code, string $ip, string $what): void
    {
        $twoStep = TwoStepLogin::currentFor($person);
        $password = is_string($password) ? $password : '';
        $code = is_string($code) ? trim($code) : '';
        if ($password === '') {
            throw ValidationException::withMessages([self::PASSWORD => 'Type your current password.']);
        }
        if ($twoStep !== null && $code === '') {
            throw ValidationException::withMessages([self::CODE => 'Type the code from your app.']);
        }

        $throttle = LoginThrottle::reauthenticate($person, $ip);
        if (($paused = $throttle->attempt()) !== null) {
            throw ValidationException::withMessages([self::PASSWORD => $paused]);
        }

        $hash = $person->getAuthPassword();
        $passwordRight = is_string($hash) && $hash !== '' && Hash::check($password, $hash);
        // The code is checked only after a right password, so a wrong password never uses up a code.
        if (! $passwordRight || ($twoStep !== null && ! $twoStep->acceptCode($code))) {
            AuditTrail::record('core', 'reauth_failed', "{contact:{$person->id}} typed a wrong password or code to {$what}.", $person);
            $throttle->fail();

            // One message either way, so a stolen session does not learn that the password was right.
            throw ValidationException::withMessages([self::PASSWORD => $twoStep === null
                ? 'That is not your current password.'
                : 'The password or the code is not right.']);
        }
        $throttle->clear();
    }
}
