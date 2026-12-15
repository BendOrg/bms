<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Security\IpGuard;
use Modules\Core\TwoStep\Authenticator;
use Modules\Core\TwoStep\RecoveryCodes;
use Modules\Core\TwoStep\SetUpTwoStep;

/**
 * A person sets up two-step log-in for themself from My details, and makes new recovery codes.
 * There is no way to switch it off: only a system admin resets it.
 */
class TwoStepSetupController extends Controller
{
    public function show(Request $request, Authenticator $authenticator)
    {
        $user = $request->user();
        if (TwoStepLogin::currentFor($user) !== null) {
            return redirect('/me');
        }
        $secret = $request->session()->get('two_step.new_secret');
        if (! is_string($secret)) {
            $secret = $authenticator->newSecret();
            $request->session()->put('two_step.new_secret', $secret);
        }

        return view('core::two-step.setup', [
            'qr' => $authenticator->qrCodeSvg((string) $user->email, $secret),
            'secretText' => trim(chunk_split($secret, 4, ' ')),
        ]);
    }

    public function store(Request $request, SetUpTwoStep $setUp)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $secret = $request->session()->get('two_step.new_secret');
        if (! is_string($secret)) {
            return redirect('/me/two-step');
        }

        try {
            $codes = $setUp->confirm($request->user(), $secret, $data['code']);
        } catch (DomainException) {
            return redirect('/me')->withErrors(['two_step' => 'Two-step log-in is already set up.']);
        }
        if ($codes === null) {
            return back()->withErrors(['code' => 'That code is not right. Check the code in your app and try again.']);
        }

        $request->session()->forget('two_step.new_secret');
        $request->session()->flash('two_step.codes', $codes);

        return redirect('/me/two-step/codes');
    }

    public function codes(Request $request)
    {
        $codes = $request->session()->get('two_step.codes');
        if (! is_array($codes) || $codes === []) {
            return redirect('/me');
        }

        return view('core::two-step.codes', ['codes' => $codes]);
    }

    public function renew(Request $request, RecoveryCodes $recoveryCodes, IpGuard $ipGuard)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $login = TwoStepLogin::currentFor($request->user());
        if ($login === null) {
            return redirect('/me')->withErrors(['two_step' => 'Two-step log-in is not set up.']);
        }
        $user = $request->user();
        $key = 'two-step-renew|'.$user->id;
        $minutes = (int) config('bms.login_lockout_minutes');
        if (RateLimiter::tooManyAttempts($key, (int) config('bms.login_max_attempts'))) {
            return redirect('/me')->withErrors(['code' => "Too many wrong tries. Please wait {$minutes} minutes and try again."]);
        }
        if (! $login->acceptCode($data['code'])) {
            RateLimiter::hit($key, $minutes * 60);
            $ipGuard->recordFailure((string) $request->ip());
            AuditTrail::record('core', 'two_step_failed', "Wrong two-step code from {contact:{$user->id}} when making new recovery codes.", $user);

            return redirect('/me')->withErrors(['code' => 'That code is not right. Use the current code from your app.']);
        }
        RateLimiter::clear($key);

        $request->session()->flash('two_step.codes', $recoveryCodes->renew($login, 'New recovery codes made'));

        return redirect('/me/two-step/codes');
    }
}
