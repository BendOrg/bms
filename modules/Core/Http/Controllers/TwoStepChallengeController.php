<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Http\Middleware\RequireTwoStep;
use Modules\Core\Logins\Landing;
use Modules\Core\Logins\WorkingLogin;
use Modules\Core\Mail\RecoveryCodeUsed;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Pages\Format;
use Modules\Core\Security\KnownBrowser;
use Modules\Core\Security\LoginThrottle;
use Modules\Core\Security\SecurityConfig;
use Modules\Core\Support\BendDate;
use Modules\Core\TwoStep\RecoveryCodes;

/**
 * The second log-in step. After a right password, a person with two-step log-in is not logged in until
 * they give a code from their app or one of their recovery codes. Wrong codes count like wrong passwords,
 * and also per person from every address. The pending step works only from the address that gave the password.
 */
class TwoStepChallengeController extends Controller
{
    public function show(Request $request): RedirectResponse|View
    {
        if ($this->pending($request) === null) {
            return $this->again($request);
        }

        return view('core::auth.two-step', ['recovery' => $request->boolean('recovery')]);
    }

    public function verify(Request $request, RecoveryCodes $recoveryCodes): RedirectResponse
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return $this->again($request);
        }
        $data = $request->validate([
            'code' => ['nullable', 'required_without:recovery', 'string', 'max:20'],
            'recovery' => ['nullable', 'string', 'max:40'],
        ]);
        $useRecovery = filled($data['recovery'] ?? null);
        $field = $useRecovery ? 'recovery' : 'code';
        $page = route('core.login.two-step', $useRecovery ? ['recovery' => 1] : [], false);

        // The log-in may have been switched off, withdrawn or reset since the password was given.
        $user = Auth::getProvider()->retrieveByCredentials(WorkingLogin::credentials() + ['id' => $pending['contact']]);
        if (! $user instanceof Contact) {
            $request->session()->forget('two_step.pending');

            return redirect()->route('core.login')->withErrors(['email' => WorkingLogin::FAILED]);
        }
        $login = TwoStepLogin::currentFor($user);
        if ($login === null) {
            return $this->again($request);
        }

        $throttle = LoginThrottle::logIn($pending['email'], (string) $request->ip());
        if (($paused = $throttle->attempt()) !== null) {
            return redirect($page)->withErrors([$field => $paused]);
        }
        $person = LoginThrottle::secondStep($user);
        if (($paused = $person->attempt()) !== null) {
            $throttle->release();

            return redirect($page)->withErrors([$field => $paused]);
        }

        $right = $useRecovery
            ? $recoveryCodes->use($login, (string) $data['recovery'])
            : $login->acceptCode((string) $data['code']);

        if (! $right) {
            AuditTrail::record('core', 'two_step_failed', 'Wrong two-step code for {email}.',
                personal: AuditTrail::emailSlot($pending['email'], $user->id));
            $throttle->fail();
            $person->fail();

            return redirect($page)->withErrors([$field => $useRecovery
                ? 'That recovery code is not right, or it was used already.'
                : 'That code is not right. Use the current code from your app, or a recovery code.']);
        }

        $throttle->clear();
        $person->clear();
        LoginThrottle::account($user)->clear();
        // As in LoginController: nothing of an earlier visitor's session outlives the log-in (#440).
        $request->session()->flush();
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(RequireTwoStep::VERIFIED, $login->getKey());
        KnownBrowser::remember($request, $user);
        $how = $useRecovery ? 'with a recovery code' : 'with two-step log-in';
        AuditTrail::record('core', 'login', "{$user->auditRef()} logged in {$how}.", $user);
        if ($useRecovery) {
            // The code is used up and the log-in done; a mail that fails must not undo either (#161).
            $left = $login->codesLeft();
            DB::afterCommit(function () use ($user, $left) {
                try {
                    Mail::to($user->email)->send(new RecoveryCodeUsed((string) $user->getAttribute('name'), Format::dateLong(BendDate::now()), $left));
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }

        return Landing::after($pending['intended']);
    }

    /**
     * The log-in waiting for its second step, while it is fresh and asked for from the address that gave
     * the password; any other is forgotten.
     *
     * @return array{contact: int, email: string, at: int, ip: string, intended: mixed}|null
     */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get('two_step.pending');
        if (! is_array($pending) || ! is_int($pending['contact'] ?? null) || ! is_int($pending['at'] ?? null)
            || ! is_string($pending['email'] ?? null) || ! is_string($pending['ip'] ?? null)) {
            return null;
        }
        if ($pending['ip'] !== (string) $request->ip()) {
            return null;
        }
        if (now()->timestamp - $pending['at'] > SecurityConfig::int('two_step_pending_minutes') * 60) {
            return null;
        }

        return $pending + ['intended' => '/'];
    }

    private function again(Request $request): RedirectResponse
    {
        $request->session()->forget('two_step.pending');

        return redirect()->route('core.login')->with('status', 'Please log in again.');
    }
}
