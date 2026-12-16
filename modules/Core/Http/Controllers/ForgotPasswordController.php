<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Logins\SendForgotLink;
use Modules\Core\Models\Contact;
use Modules\Core\Security\IpGuard;
use Modules\Core\Security\SecurityConfig;
use Modules\Core\Security\Turnstile;
use Modules\Core\Security\TurnstileNotConfigured;

/**
 * The "Forgot your password?" page (#90). It never tells whether an email has a log-in: every
 * valid request gets the same answer, the mail goes out later from the queue, and a request
 * never counts towards an IP block.
 */
class ForgotPasswordController extends Controller
{
    /** The one answer to every request, so it never shows whether the email has a log-in. */
    public static function answer(): string
    {
        $hours = SecurityConfig::int('password_link_hours');

        return 'If this email has a BMS log-in, we have sent it a link to choose a new password. The link works once, for '.$hours.' '.($hours === 1 ? 'hour' : 'hours').'. Check your spam folder if nothing arrives.';
    }

    public function __construct(private AuditTrail $audit, private IpGuard $ipGuard) {}

    public function show(): View
    {
        TurnstileNotConfigured::check();

        return view('core::auth.forgot-password');
    }

    public function store(Request $request): RedirectResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => trim($request->input('email'))]);
        }
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
            Turnstile::FIELD => [new Turnstile($request->ip())],
        ]);
        $email = Str::lower($data['email']);
        $ip = (string) $request->ip();

        if (! $this->ipGuard->isWhitelisted($ip)
            && ! RateLimiter::attempt('forgot-ip|'.IpGuard::subject($ip), SecurityConfig::int('forgot_max_per_ip_hour'), fn () => true, 3600)) {
            throw ValidationException::withMessages([
                'email' => 'Too many requests from your internet address. Please try again in an hour.',
            ]);
        }

        // The same log-ins that may log in: contacts without one may share its email.
        $login = Contact::query()
            ->where('login_email', $email)
            ->whereNull('withdrawn_at')
            ->where('login', '!=', LoginKind::None->value)
            ->where('active', true)
            ->first();

        if ($login === null) {
            $this->audit->record('core', 'password_forgot_unknown', 'Forgot-password request for {email}: no log-in.', personal: AuditTrail::emailSlot($email));
        } elseif (! Cache::add(SendForgotLink::windowKey($login->id), true, SecurityConfig::int('forgot_link_minutes') * 60)) {
            $minutes = SecurityConfig::int('forgot_link_minutes');
            $this->audit->record('core', 'password_forgot_throttled', "Forgot-password request for {email} within {$minutes} minutes of the last one: no mail sent.", $login, personal: AuditTrail::emailSlot($email, $login->id));
        } else {
            $this->audit->record('core', 'password_forgot_requested', 'Forgot-password link requested for {email}.', $login, personal: AuditTrail::emailSlot($email, $login->id));
            SendForgotLink::dispatch($login->id);
        }

        return redirect()->route('password.forgot')->with('status', self::answer());
    }
}
