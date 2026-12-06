<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;

class LoginController extends Controller
{
    public function __construct(private AuditTrail $audit) {}

    public function show()
    {
        return view('core::auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);
        $email = Str::lower($credentials['email']);
        $key = $email.'|'.$request->ip();
        $max = config('bms.login_max_attempts');

        $lock = 'lock|'.$key;
        $minutes = config('bms.login_lockout_minutes');

        // The pause runs 15 minutes from the 5th wrong try: that try sets a separate lock.
        if (RateLimiter::tooManyAttempts($lock, 1)) {
            if (Cache::add('paused-audited|'.$key, true, RateLimiter::availableIn($lock))) {
                $this->audit->record('core', 'login_paused', "Log-in paused for {$email}: too many wrong tries.");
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
            fn ($query) => $query->whereNull('withdrawn_at')->where('access_level', '!=', AccessLevel::None->value),
        ], false);

        if (! $ok) {
            RateLimiter::hit($key, $minutes * 60);
            if (RateLimiter::attempts($key) >= $max) {
                RateLimiter::hit($lock, $minutes * 60);
                RateLimiter::clear($key);
            }
            $this->audit->record('core', 'login_failed', "Failed log-in for {$email}.");

            throw ValidationException::withMessages(['email' => $this->hasNoLogin($email, $credentials['password'])
                ? 'This contact has no log-in.'
                : 'The email or password is wrong, or this log-in is switched off.']);
        }

        RateLimiter::clear($key);
        RateLimiter::clear($lock);
        $request->session()->regenerate();
        $user = Auth::user();
        $this->audit->record('core', 'login', "{$user->name} logged in.", $user);

        $intended = $request->session()->pull('url.intended', '/');
        $path = parse_url($intended, PHP_URL_PATH) ?: '/';

        // A partial is a fragment for htmx, never a page to land on.
        return redirect(str_starts_with($path, '/partials/') ? '/' : $intended);
    }

    /**
     * Whether the right password belongs to a contact without a log-in (one whose level was taken away
     * keeps its old password). Only the right password says so, so a guess learns nothing.
     */
    private function hasNoLogin(string $email, string $password): bool
    {
        return Contact::query()
            ->where('email', $email)
            ->where('access_level', AccessLevel::None->value)
            ->whereNull('withdrawn_at')
            ->whereNotNull('password')
            ->get()
            ->contains(fn (Contact $contact) => Hash::check($password, $contact->password));
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user instanceof Contact) {
            $this->audit->record('core', 'logout', "{$user->name} logged out.", $user);
        }

        Auth::guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
