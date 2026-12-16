<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Security\LoginThrottle;
use Modules\Core\Security\Turnstile;
use Modules\Core\Security\TurnstileNotConfigured;

class LoginController extends Controller
{
    /** One message for every failure, so the page never tells which emails BMS knows (#78). */
    public const FAILED = 'The email or password is wrong, or this log-in is switched off.';

    public function __construct(private AuditTrail $audit) {}

    public function show(): View
    {
        TurnstileNotConfigured::check();

        return view('core::auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);
        $email = Str::lower($credentials['email']);
        $throttle = LoginThrottle::logIn($email, (string) $request->ip());
        // A paused email and address is told so before Cloudflare is asked: that call is slow (#159).
        if (($paused = $throttle->paused()) !== null) {
            throw ValidationException::withMessages(['email' => $paused]);
        }
        $request->validate([Turnstile::FIELD => [new Turnstile($request->ip())]]);
        if (($paused = $throttle->attempt()) !== null) {
            throw ValidationException::withMessages(['email' => $paused]);
        }

        $check = self::canLogIn() + ['email' => $credentials['email'], 'password' => $credentials['password']];
        $provider = Auth::getProvider();
        $user = $provider->retrieveByCredentials($check);

        // The log-in's own count, from every address and however the email was written (#156). A paused
        // log-in is refused before its password is checked, and the try still counts against the address.
        $account = $user instanceof Contact ? LoginThrottle::account($user) : null;
        if ($account !== null && ($paused = $account->attempt()) !== null) {
            $throttle->fail();

            throw ValidationException::withMessages(['email' => $paused]);
        }

        if (! $user instanceof Contact) {
            // As slow as a wrong password for a known email, so the answer's time does not tell which emails have a log-in (#157).
            Hash::check($credentials['password'], self::dummyHash());
        }
        if (! $user instanceof Contact || ! $provider->validateCredentials($user, $check)) {
            $this->audit->record('core', 'login_failed', 'Failed log-in for {email}.', personal: AuditTrail::emailSlot($email));
            $throttle->fail();
            $account?->fail();

            throw ValidationException::withMessages(['email' => self::FAILED]);
        }
        if (config('hashing.rehash_on_login', true)) {
            $provider->rehashPasswordIfRequired($user, $check);
        }

        $intended = $request->session()->pull('url.intended', '/');

        if (TwoStepLogin::currentFor($user) !== null) {
            // Not logged in yet: the code comes first. Earlier wrong tries stay counted until it does.
            $throttle->release();
            $account->release();
            $request->session()->regenerate();
            $request->session()->put('two_step.pending', [
                'contact' => $user->getKey(), 'email' => $email, 'at' => now()->timestamp, 'ip' => (string) $request->ip(),
                'intended' => $intended,
            ]);

            return redirect('/login/two-step');
        }

        $throttle->clear();
        $account->clear();
        // An earlier password step that is still waiting for its code must not outlive this log-in.
        $request->session()->forget('two_step.pending');
        Auth::login($user);
        $request->session()->regenerate();
        $this->audit->record('core', 'login', "{$user->auditRef()} logged in.", $user);

        return self::landing($intended);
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

    /**
     * What a contact needs to log in, as credentials for the user provider: an active, current log-in.
     * Only a log-in signs in: contacts without one may share its email.
     *
     * @return array<int|string, mixed>
     */
    public static function canLogIn(): array
    {
        return [
            'active' => true,
            fn ($query) => $query->whereNull('withdrawn_at')->where('login', '!=', LoginKind::None->value),
        ];
    }

    /**
     * A hash of no one's password, made with the current hashing settings so that checking against it costs what
     * checking a real one does. Made once and kept; a change of settings (bcrypt rounds) makes a new one.
     */
    public static function dummyHash(): string
    {
        $settings = md5((string) json_encode([config('hashing.driver'), config('hashing.bcrypt'), config('hashing.argon')]));

        return Cache::rememberForever('login-dummy-hash|'.$settings, fn () => Hash::make(Str::random(40)));
    }

    /** Where a log-in lands: the page asked for, but a partial is a fragment for htmx, never a page to land on. */
    public static function landing(mixed $intended): RedirectResponse
    {
        $intended = is_string($intended) && $intended !== '' ? $intended : '/';
        $path = parse_url($intended, PHP_URL_PATH) ?: '/';

        return redirect(str_starts_with($path, '/partials/') ? '/' : $intended);
    }
}
