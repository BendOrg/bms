<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Http\Middleware\RequireTwoStep;
use Modules\Core\Logins\Reauthenticate;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Pages\PersonPages;
use Modules\Core\Security\LoginThrottle;
use Modules\Core\TwoStep\Authenticator;
use Modules\Core\TwoStep\RecoveryCodes;
use Modules\Core\TwoStep\SetUpTwoStep;

/**
 * A person sets up two-step log-in for themself from My details, and makes new recovery codes.
 * There is no way to switch it off: only a system admin resets it.
 */
class TwoStepSetupController extends Controller
{
    public function __construct(private readonly PersonPages $pages) {}

    private const NO_STORE = 'no-store, private';

    public function show(Request $request, Authenticator $authenticator): RedirectResponse|Response
    {
        $user = $request->user();
        if (TwoStepLogin::currentFor($user) !== null) {
            return redirect()->to($this->pages->own());
        }
        $secret = $request->session()->get('two_step.new_secret');
        if (! is_string($secret)) {
            $secret = $authenticator->newSecret();
            $request->session()->put('two_step.new_secret', $secret);
        }

        // The page shows the secret: the browser must not keep a copy of it.
        return response()->view('core::two-step.setup', [
            'qr' => $authenticator->qrCodeSvg((string) $user->email, $secret),
            'secretText' => trim(chunk_split($secret, 4, ' ')),
        ])->header('Cache-Control', self::NO_STORE);
    }

    public function store(Request $request, SetUpTwoStep $setUp, Reauthenticate $reauthenticate): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $secret = $request->session()->get('two_step.new_secret');
        if (! is_string($secret)) {
            return redirect()->route('core.me.two-step');
        }
        // An open session alone must not bind an authenticator: after that, the person's other sessions end (#155).
        if (TwoStepLogin::currentFor($request->user()) === null) {
            $reauthenticate->check($request->user(), $request->input(Reauthenticate::PASSWORD), null, (string) $request->ip(), 'set up two-step log-in');
        }

        try {
            $codes = $setUp->confirm($request->user(), $secret, $data['code']);
        } catch (DomainException) {
            return redirect()->to($this->pages->own())->withErrors(['two_step' => 'Two-step log-in is already set up.']);
        }
        if ($codes === null) {
            return back()->withErrors(['code' => 'That code is not right. Check the code in your app and try again.']);
        }

        // This session typed a right code, so it has passed the second step for the new record; any other
        // session of the person's is logged out on its next request.
        $request->session()->put(RequireTwoStep::VERIFIED, TwoStepLogin::currentFor($request->user())?->getKey());
        $request->session()->forget('two_step.new_secret');
        $request->session()->flash('two_step.codes', $codes);

        return redirect()->route('core.me.two-step.codes');
    }

    public function codes(Request $request): RedirectResponse|Response
    {
        $codes = $request->session()->get('two_step.codes');
        if (! is_array($codes) || $codes === []) {
            return redirect()->to($this->pages->own());
        }

        return response()->view('core::two-step.codes', ['codes' => $codes])->header('Cache-Control', self::NO_STORE);
    }

    public function renew(Request $request, RecoveryCodes $recoveryCodes): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $login = TwoStepLogin::currentFor($request->user());
        if ($login === null) {
            return redirect()->to($this->pages->own())->withErrors(['two_step' => 'Two-step log-in is not set up.']);
        }
        $user = $request->user();
        $throttle = LoginThrottle::newRecoveryCodes($user, (string) $request->ip());
        if (($paused = $throttle->attempt()) !== null) {
            return redirect()->to($this->pages->own())->withInput($request->only('dialog'))->withErrors(['code' => $paused]);
        }
        if (! $login->acceptCode($data['code'])) {
            AuditTrail::record('core', 'two_step_failed', "Wrong two-step code from {contact:{$user->id}} when making new recovery codes.", $user);
            $throttle->fail();

            return redirect()->to($this->pages->own())->withInput($request->only('dialog'))->withErrors(['code' => 'That code is not right. Use the current code from your app.']);
        }
        $throttle->clear();

        $request->session()->flash('two_step.codes', $recoveryCodes->renew($login, 'New recovery codes made'));

        return redirect()->route('core.me.two-step.codes');
    }
}
