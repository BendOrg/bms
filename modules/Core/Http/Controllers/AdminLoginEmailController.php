<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Logins\LoginEmailChange;
use Modules\Core\Logins\Reauthenticate;
use Modules\Core\Models\Contact;
use Modules\Core\Security\IpGuard;
use Modules\Core\Security\LoginThrottle;
use Modules\Core\Security\Turnstile;
use Modules\Core\Security\TurnstileNotConfigured;

/**
 * The link mailed to the new address when a system admin asks to move someone's log-in email (#316). It
 * opens without a log-in, and the log-in moves only once its owner types their password, and the code from
 * their app when they use two-step log-in. Whoever holds the link is the address the admin chose, so it is
 * guarded as the log-in page is (#321): the robot check, and wrong tries counted towards the log-in's own
 * pause as well as Reauthenticate's. The page looks the same whether or not the person uses two-step log-in.
 * While someone else is logged in in the same browser the link refuses, so nobody confirms in another
 * person's session.
 */
class AdminLoginEmailController extends Controller
{
    public const GONE = 'This link does not work any more. It may be too old, a newer one may have been sent, or it was used already. Ask a system admin for a new one.';

    public const SOMEONE_ELSE = 'Someone else is logged in in this browser. Log out first, then open the link again.';

    public function show(Request $request, LoginEmailChange $change, string $token): View
    {
        TurnstileNotConfigured::check();
        $pending = $change->adminRequestFor($token);
        $someoneElse = $pending !== null && $this->someoneElse($request, $pending['person']);

        return view('core::auth.login-email-confirm', [
            'token' => $token,
            'newEmail' => $pending === null || $someoneElse ? null : $pending['new'],
            'refusal' => match (true) {
                $pending === null => self::GONE,
                $someoneElse => self::SOMEONE_ELSE,
                default => null,
            },
        ]);
    }

    public function confirm(Request $request, LoginEmailChange $change, Reauthenticate $reauthenticate, IpGuard $ipGuard, string $token): RedirectResponse
    {
        $pending = $change->adminRequestFor($token);
        if ($pending === null) {
            // A link that was never sent counts towards blocking the address, as a bad password link does.
            $ipGuard->recordFailure((string) $request->ip());
            throw ValidationException::withMessages([Reauthenticate::PASSWORD => self::GONE]);
        }
        $person = $pending['person'];
        if ($this->someoneElse($request, $person)) {
            throw ValidationException::withMessages([Reauthenticate::PASSWORD => self::SOMEONE_ELSE]);
        }

        $request->validate([Turnstile::FIELD => [new Turnstile($request->ip())]]);

        $reauthenticate->check($person, $request->input(Reauthenticate::PASSWORD), $request->input(Reauthenticate::CODE),
            (string) $request->ip(), 'confirm the log-in email a system admin asked for', LoginThrottle::account($person), hideTwoStep: true);
        if (! $change->confirmAdminRequest($token)) {
            throw ValidationException::withMessages([Reauthenticate::PASSWORD => self::GONE]);
        }

        // Every session of theirs ended with the move, this browser's too when they were logged in here.
        if (Auth::id() !== null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('core.login')->with('status', "Your log-in email is now {$pending['new']}. Log in with it and your password.");
    }

    private function someoneElse(Request $request, Contact $person): bool
    {
        $signedIn = $request->user();

        return $signedIn !== null && (int) $signedIn->getAuthIdentifier() !== $person->id;
    }
}
