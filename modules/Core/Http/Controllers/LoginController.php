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
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Logins\Landing;
use Modules\Core\Logins\WorkingLogin;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Security\KnownBrowser;
use Modules\Core\Security\LoginThrottle;
use Modules\Core\Security\Turnstile;
use Modules\Core\Security\TurnstileNotConfigured;

class LoginController extends Controller
{
    public function __construct(private AuditTrail $audit) {}

    public function show(): View
    {
        TurnstileNotConfigured::check();

        return view('core::auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'max:255', 'email'],
            'password' => ['required', 'string', 'max:1000'],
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

        $check = WorkingLogin::credentials() + ['email' => $credentials['email'], 'password' => $credentials['password']];
        $provider = Auth::getProvider();
        $user = $provider->retrieveByCredentials($check);

        // The log-in's own count, from every address and however the email was written (#156). A paused
        // log-in is refused before its password is checked, and the try still counts against the address.
        // An email with no log-in is counted alike, so both answer the same (#320). During a pause, a browser
        // the log-in finished logging in from before still gets its password checked, so nobody else can keep
        // the owner out by guessing; its tries count against a smaller limit of their own.
        $account = $user instanceof Contact ? LoginThrottle::account($user) : LoginThrottle::unknownAccount($email);
        if (($paused = $account->attempt()) !== null) {
            if ($user instanceof Contact && KnownBrowser::has($request, $user)) {
                $account = LoginThrottle::knownBrowsers($user);
                $paused = $account->attempt();
            }
            if ($paused !== null) {
                $throttle->fail();

                throw ValidationException::withMessages(['email' => $paused]);
            }
        }

        if (! $user instanceof Contact) {
            // As slow as a wrong password for a known email, so the answer's time does not tell which emails have a log-in (#157).
            Hash::check($credentials['password'], self::dummyHash());
        }
        if (! $user instanceof Contact || ! $provider->validateCredentials($user, $check)) {
            $this->audit->record('core', 'login_failed', 'Failed log-in for {email}.', personal: AuditTrail::emailSlot($email));
            $throttle->fail();
            $account->fail();

            throw ValidationException::withMessages(['email' => WorkingLogin::FAILED]);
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
            // A right password is worth knowing even before the code: a leaked one shows here first (#161).
            $this->audit->record('core', 'password_accepted', "{$user->auditRef()} gave the right password and is waiting for the two-step code.", $user);

            return redirect()->route('core.login.two-step');
        }

        $throttle->clear();
        $account->clear();
        // Nothing of an earlier visitor's session may outlive this log-in: not a password step still waiting for
        // its code, nor an authenticator secret somebody else prepared and copied (#440).
        $request->session()->flush();
        Auth::login($user);
        $request->session()->regenerate();
        KnownBrowser::remember($request, $user);
        $this->audit->record('core', 'login', "{$user->auditRef()} logged in.", $user);

        return Landing::after($intended);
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

        return redirect()->route('core.login');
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
}
