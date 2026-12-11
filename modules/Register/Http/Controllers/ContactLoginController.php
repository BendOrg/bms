<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Mail\PasswordLink;
use Modules\Core\Models\Contact;

/**
 * The log-in controls on a contact's page: the level (giving a contact without a log-in a level sends the
 * invitation), switch off and on, and a new password link. An htmx request gets the log-in panel back.
 */
class ContactLoginController extends Controller
{
    public function level(Request $request, Contact $contact, InviteUser $invite)
    {
        Gate::authorize('change-level', $contact);
        // A withdrawn contact never holds a log-in.
        abort_if($contact->withdrawn_at !== null, 422, 'A withdrawn contact cannot be given a log-in.');

        // Taking a log-in away (level None) is not done here; withdrawing the contact does it. Nobody is
        // invited as a former resident: the nightly job sets that level when someone leaves.
        $allowed = $contact->hasLogin() ? AccessLevel::logins() : AccessLevel::invitable();
        $validator = Validator::make($request->all(), [
            'access_level' => ['required', Rule::enum(AccessLevel::class)->only($allowed), new LoginEmailRule($contact)],
        ], ['access_level.required' => 'Pick a level.', 'access_level.enum' => 'Pick one of the levels shown.']);
        if ($validator->fails()) {
            return $this->panelOr($request, $contact, $validator->errors()->first('access_level'), fn () => throw new ValidationException($validator));
        }
        $new = AccessLevel::from($validator->validated()['access_level']);

        if (! $contact->hasLogin()) {
            return $this->giveLogin($request, $contact, $new, $invite);
        }

        $old = $contact->access_level;
        if ($new !== $old) {
            DB::transaction(function () use ($contact, $new, $old, $request) {
                $before = ['access_level' => $old->value];
                $after = ['access_level' => $new->value];
                // Someone who comes back gets a level as a new contact would: that clears the day they
                // left and switches the log-in back on.
                if ($old === AccessLevel::FormerResident) {
                    $before += ['left_on' => $contact->left_on?->toDateString(), 'active' => $contact->active];
                    $after += ['left_on' => null, 'active' => true];
                    $contact->left_on = null;
                    $contact->active = true;
                }
                $contact->access_level = $new;
                $contact->save();
                AuditTrail::record('core', 'level_change', "{$request->user()->name} changed {$contact->name} from {$old->label()} to {$new->label()}.", $contact,
                    $before, $after);
            });
        }

        return $this->panelOr($request, $contact, null, fn () => redirect("/contacts/{$contact->id}")->with('status', "{$contact->name} is now {$new->label()}."));
    }

    public function switchOff(Request $request, Contact $contact)
    {
        Gate::authorize('manage-logins');
        abort_if($contact->is($request->user()), 403, 'You cannot switch off your own log-in.');
        abort_unless($contact->hasLogin(), 422, 'This contact has no log-in to switch off.');

        $message = 'Give a reason for switching this log-in off.';
        $validator = Validator::make($request->all(), ['reason' => ['required', 'string', 'max:200']], ['reason.required' => $message]);
        $validator->after(function ($v) use ($request, $message) {
            if (trim((string) $request->input('reason')) === '') {
                $v->errors()->add('reason', $message);
            }
        });
        if ($validator->fails()) {
            return $this->panelOr($request, $contact, $validator->errors()->first('reason'), fn () => throw new ValidationException($validator));
        }

        $reason = trim($request->string('reason')->toString());

        if ($contact->active) {
            DB::transaction(function () use ($contact, $reason, $request) {
                $contact->active = false;
                $contact->save();
                AuditTrail::record('core', 'switch_off', Str::limit("{$request->user()->name} switched off {$contact->name}'s log-in: {$reason}", 255, ''), $contact,
                    ['active' => true], ['active' => false, 'reason' => $reason]);
            });
        }

        return $this->panelOr($request, $contact, null, fn () => redirect("/contacts/{$contact->id}")->with('status', "{$contact->name}'s log-in is switched off."));
    }

    public function switchOn(Request $request, Contact $contact)
    {
        Gate::authorize('manage-logins');
        abort_if($contact->withdrawn_at !== null, 422, 'A withdrawn log-in cannot be switched on.');
        abort_unless($contact->hasLogin(), 422, 'This contact has no log-in to switch on.');

        if (! $contact->active) {
            DB::transaction(function () use ($contact, $request) {
                $contact->active = true;
                $contact->save();
                AuditTrail::record('core', 'switch_on', "{$request->user()->name} switched on {$contact->name}'s log-in.", $contact,
                    ['active' => false], ['active' => true]);
            });
        }

        return $this->panelOr($request, $contact, null, fn () => redirect("/contacts/{$contact->id}")->with('status', "{$contact->name}'s log-in is switched on."));
    }

    public function passwordLink(Request $request, Contact $contact, InviteUser $invite)
    {
        Gate::authorize('manage-logins');
        abort_unless($contact->hasLogin(), 422, 'This contact has no log-in, so it gets no link.');
        abort_if($contact->withdrawn_at !== null || ! $contact->active, 422, 'This log-in is switched off or withdrawn, so it gets no link.');

        $neverUsed = $contact->password_set_at === null;
        $actor = $request->user();
        $ok = $neverUsed ? $invite->send($contact, $actor) : $this->sendNewLink($contact);
        if ($ok) {
            if ($neverUsed) {
                $contact->invited_at = now();
                $contact->save();
                AuditTrail::record('core', 'invite_resent', "{$actor->name} sent {$contact->name} ({$contact->email}) a new invitation.", $contact);
            } else {
                AuditTrail::record('core', 'password_link_sent', "{$actor->name} sent {$contact->name} ({$contact->email}) a new password link.", $contact);
            }
        }

        return $this->panelOr($request, $contact, $ok ? null : 'The link could not be sent. Try again later.', fn () => $ok
            ? redirect("/contacts/{$contact->id}")->with('status', "A new password link was sent to {$contact->email}.")
            : redirect("/contacts/{$contact->id}")->with('warning', "The link could not be sent to {$contact->email}. Try again later."));
    }

    /** Gives a contact without a log-in the level, then sends the invitation once the log-in has committed. */
    private function giveLogin(Request $request, Contact $contact, AccessLevel $level, InviteUser $invite)
    {
        $inviter = $request->user();
        $user = DB::transaction(function () use ($contact, $level, $invite, $inviter) {
            $fresh = Contact::current()->lockForUpdate()->findOrFail($contact->id);
            if ($fresh->hasLogin()) {
                throw ValidationException::withMessages(['access_level' => "{$fresh->name} already has a log-in."]);
            }
            $fresh->email = Str::lower(trim((string) $fresh->email));

            return $invite->giveLogin($fresh, $level, $inviter);
        }, 3);
        $sent = $invite->send($user, $inviter);

        $message = $sent
            ? "{$user->name} has a log-in as {$level->label()}, and an invitation was sent to {$user->email}."
            : "{$user->name} has a log-in as {$level->label()}, but the invitation could not be sent to {$user->email}. Use Send a new password link below.";

        return $this->panelOr($request, $user, $sent ? null : $message, fn () => redirect("/contacts/{$user->id}")->with($sent ? 'status' : 'warning', $message));
    }

    /** Sends a new password link to someone who already has a password. A failure is audited, never thrown. */
    private function sendNewLink(Contact $contact): bool
    {
        try {
            $token = Password::createToken($contact);
            $url = route('password.set', ['token' => $token, 'email' => $contact->email]);
            Mail::to($contact->email)->send(new PasswordLink($contact->name, $url, (int) config('bms.password_link_days')));

            return true;
        } catch (\Throwable $e) {
            AuditTrail::record('core', 'password_link_failed', "Password link mail to {$contact->email} failed (".$e::class.').', $contact);

            return false;
        }
    }

    /** The log-in panel for an htmx request, with any problem shown in it; otherwise the page's own answer. */
    private function panelOr(Request $request, Contact $contact, ?string $error, \Closure $otherwise)
    {
        if ($request->hasHeader('HX-Request')) {
            return view('register::contacts._login', ['contact' => $contact->refresh(), 'error' => $error]);
        }

        return $otherwise();
    }
}
