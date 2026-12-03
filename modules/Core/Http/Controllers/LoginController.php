<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditTrail;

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

        if (RateLimiter::tooManyAttempts($key, $max)) {
            $this->audit->record('core', 'login_paused', "Log-in paused for {$email}: too many wrong tries.");

            throw ValidationException::withMessages([
                'email' => 'Too many wrong tries. Please wait '.config('bms.login_lockout_minutes').' minutes and try again.',
            ]);
        }

        $ok = Auth::attempt(
            ['email' => $credentials['email'], 'password' => $credentials['password'], 'active' => true],
            $request->boolean('remember'),
        );

        if (! $ok) {
            RateLimiter::hit($key, config('bms.login_lockout_minutes') * 60);
            $this->audit->record('core', 'login_failed', "Failed log-in for {$email}.");

            throw ValidationException::withMessages(['email' => 'The email or password is wrong, or this log-in is switched off.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $user = Auth::user();
        $this->audit->record('core', 'login', "{$user->name} logged in.", $user);

        return redirect()->intended('/');
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user instanceof User) {
            $this->audit->record('core', 'logout', "{$user->name} logged out.", $user);
        }

        Auth::guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
