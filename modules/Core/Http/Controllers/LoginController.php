<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Modules\Core\Security\IpGuard;
use Modules\Core\Security\Turnstile;
use Modules\Core\Security\TurnstileNotConfigured;

class LoginController extends Controller
{
    public function __construct(private AuditTrail $audit, private IpGuard $ipGuard) {}

    public function show()
    {
        TurnstileNotConfigured::check();

        return view('core::auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            Turnstile::FIELD => [new Turnstile($request->ip())],
        ]);
        $email = Str::lower($credentials['email']);
        $key = $email.'|'.$request->ip();
        $max = config('bms.login_max_attempts');

        $lock = 'lock|'.$key;
        $minutes = config('bms.login_lockout_minutes');

        // The pause runs 15 minutes from the 5th wrong try: that try sets a separate lock.
        if (RateLimiter::tooManyAttempts($lock, 1)) {
            if (Cache::add('paused-audited|'.$key, true, RateLimiter::availableIn($lock))) {
                $this->audit->record('core', 'login_paused', 'Log-in paused for {email}: too many wrong tries.', personal: AuditTrail::emailSlot($email));
            }

            throw ValidationException::withMessages([
                'email' => "Too many wrong tries. Please wait {$minutes} minutes and try again.",
            ]);
        }

        $ok = Auth::attempt([
            'email' => $credentials['email'],
            'password' => $credentials['password'],
            'active' => true,
            // Only a log-in signs in: contacts without one may share its email.
            fn ($query) => $query->whereNull('withdrawn_at')->where('login', '!=', LoginKind::None->value),
        ], false);

        if (! $ok) {
            RateLimiter::hit($key, $minutes * 60);
            if (RateLimiter::attempts($key) >= $max) {
                RateLimiter::hit($lock, $minutes * 60);
                RateLimiter::clear($key);
            }
            $this->audit->record('core', 'login_failed', 'Failed log-in for {email}.', personal: AuditTrail::emailSlot($email));
            $this->ipGuard->recordFailure((string) $request->ip());

            // One message for every failure, so the page never tells which emails BMS knows (#78).
            throw ValidationException::withMessages(['email' => 'The email or password is wrong, or this log-in is switched off.']);
        }

        RateLimiter::clear($key);
        RateLimiter::clear($lock);
        $request->session()->regenerate();
        $user = Auth::user();
        $this->audit->record('core', 'login', "{$user->auditRef()} logged in.", $user);

        $intended = $request->session()->pull('url.intended', '/');
        $path = parse_url($intended, PHP_URL_PATH) ?: '/';

        // A partial is a fragment for htmx, never a page to land on.
        return redirect(str_starts_with($path, '/partials/') ? '/' : $intended);
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user instanceof Contact) {
            $this->audit->record('core', 'logout', "{$user->auditRef()} logged out.", $user);
        }

        Auth::guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
