<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Logins\LoginEmailChange;
use Modules\Core\Logins\Reauthenticate;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Pages\PersonPages;

/**
 * A person moves their own log-in to a new email (#155): they type their current password (and their
 * two-step code, if they have one), BMS mails a link to the new address, and the log-in moves once that
 * link is opened by the same person, logged in. The old address is told when it moves.
 */
class LoginEmailController extends Controller
{
    public function __construct(private readonly PersonPages $pages) {}

    public function show(Request $request): View
    {
        $person = $this->person($request);

        return view('core::me.email', [
            'person' => $person,
            'twoStep' => TwoStepLogin::currentFor($person) !== null,
        ]);
    }

    public function store(Request $request, Reauthenticate $reauthenticate, LoginEmailChange $change): RedirectResponse
    {
        $person = $this->person($request);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ], ['email.email' => "That email address doesn't look right. Please check it."]);

        $reauthenticate->check($person, $request->input(Reauthenticate::PASSWORD), $request->input(Reauthenticate::CODE),
            (string) $request->ip(), 'change their log-in email');
        $change->request($person, $data['email']);

        return redirect()->to($this->pages->own())->with('status', 'We sent a link to the new address. Your log-in email changes once you open it; until then you log in as before.');
    }

    public function confirmShow(Request $request, LoginEmailChange $change, string $token): View
    {
        $person = $this->person($request);

        return view('core::me.email-confirm', ['newEmail' => $change->pendingFor($person, $token), 'token' => $token]);
    }

    public function confirm(Request $request, LoginEmailChange $change, string $token): RedirectResponse
    {
        $person = $this->person($request);
        if (! $change->confirm($person, $token)) {
            return redirect()->route('core.me.email')->withErrors(['email' => 'That link does not work any more. Please ask again.']);
        }

        return redirect()->to($this->pages->own())->with('status', "Your log-in email is now {$person->email}. Use it the next time you log in.");
    }

    /** The person signed in, who may change their own details (a leaving user too, as on My details). */
    private function person(Request $request): Contact
    {
        $person = $request->user();
        abort_unless($person instanceof Contact && $person->withdrawn_at === null && $person->hasLogin(), 404);
        abort_if(! $person->isLeavingUser() && Gate::forUser($person)->denies('edit-my-details'), 403, 'You can read your details but not change them.');

        return $person;
    }
}
