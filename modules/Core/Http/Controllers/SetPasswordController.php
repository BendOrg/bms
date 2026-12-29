<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Logins\WorkingLogin;
use Modules\Core\Mail\PasswordWasSet;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Security\IpGuard;
use Modules\Core\Security\LoginThrottle;
use Modules\Core\Security\SecurityConfig;
use Modules\Core\Security\Turnstile;
use Modules\Core\Security\TurnstileNotConfigured;
use Modules\Core\Support\BendDate;

class SetPasswordController extends Controller
{
    public function __construct(private AuditTrail $audit, private IpGuard $ipGuard) {}

    public function show(Request $request, string $token): View
    {
        TurnstileNotConfigured::check();

        return view('core::auth.set-password', [
            'token' => $token,
            'email' => is_string($request->query('email')) ? $request->query('email') : '',
            'minLength' => SecurityConfig::int('password_min_length'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'max:255', 'email'],
            // Long enough and not known from data breaches; no rules about digits or symbols (#78).
            'password' => ['required', 'string', 'max:72', 'confirmed',
                PasswordRule::min(SecurityConfig::int('password_min_length'))->uncompromised()],
            Turnstile::FIELD => [new Turnstile($request->ip())],
        ], [
            'password.uncompromised' => 'This password appears in known data breaches. Please choose another one.',
        ]);

        $owner = null;
        $status = Password::reset(
            // Only a working log-in gets a password: contacts without one may share its email, and a log-in
            // switched off since the link was sent is refused.
            WorkingLogin::credentials() + ['email' => $data['email'], 'token' => $data['token'], 'password' => $data['password']],
            function (Contact $user, string $password) use (&$owner): void {
                $user->password = $password;
                $user->password_set_at = now();
                // The link went to this address, so its owner reads it: a log-in is given back only here (#319).
                $user->confirmed_email = Str::lower((string) $user->email);
                $user->setRememberToken(Str::random(60));
                $user->save();
                $this->audit->record('core', 'password_set', "{$user->auditRef()} set a password from a one-time link.", $user);
                $owner = $user;
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            $this->audit->record('core', 'password_link_refused', "One-time password link refused for {email} ({$status}).", personal: AuditTrail::emailSlot((string) $data['email']));
            $this->ipGuard->recordFailure((string) $request->ip());

            throw ValidationException::withMessages([
                'email' => 'This link has already been used, has expired, or is not valid. Ask for a new one with Forgot your password?',
            ]);
        }

        // Told at the log-in's own address only, once the password is saved; a mail that fails does not undo it (#161).
        if ($owner instanceof Contact) {
            // Whoever read the link may log in at once: a pause someone else kept alive by guessing ends here (#320).
            LoginThrottle::account($owner)->clear();
            DB::afterCommit(function () use ($owner) {
                try {
                    Mail::to($owner->email)->send(new PasswordWasSet((string) $owner->getAttribute('name'), Format::dateLong(BendDate::now())));
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }

        return redirect()->route('core.login')->with('status', 'Your password is set. You can log in now.');
    }
}
