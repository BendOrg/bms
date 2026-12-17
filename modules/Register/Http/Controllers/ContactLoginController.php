<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Logins\LastSystemAdmin;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\TwoStep\ResetTwoStep;
use Modules\Register\Http\Requests\WithdrawRequest;

/**
 * The log-in controls on a contact's page, all for system admins only: setting the log-in flag (giving a
 * log-in in some access groups, which sends the invitation; making a log-in a user or a system admin;
 * ending it), and switching it off and on. Nobody changes their own log-in, and the
 * last system admin stays. An htmx request gets the log-in panel back.
 *
 * Each action finds the contact by id among all contacts, withdrawn ones included, as the route binding
 * used to; flag() and switchOn() refuse a withdrawn one with their own message.
 */
class ContactLoginController extends Controller
{
    /**
     * Sets the log-in flag: none (ends the log-in), user or system admin. A leaving user is set only by the
     * leavers job. Giving a log-in may put the person into access groups in the same step. The last system
     * admin is never made a user or left without a log-in.
     */
    public function flag(Request $request, int $contact, InviteUser $invite): View|RedirectResponse
    {
        $contact = Contact::query()->findOrFail($contact);
        $actor = $request->user();
        abort_unless($actor->isSystemAdmin(), 403, 'Only a system admin can change a log-in.');
        abort_if($contact->is($actor), 403, 'You cannot change your own log-in.');
        // A withdrawn contact never holds a log-in.
        abort_if($contact->withdrawn_at !== null, 422, 'A withdrawn contact cannot be given a log-in.');
        abort_if($contact->isRemoved() || $contact->isRemovalWaiting(), 422, Contact::REMOVAL_WAITING);

        $allowed = [LoginKind::None, LoginKind::User, LoginKind::SystemAdmin];
        $validator = Validator::make($request->all(), [
            'login' => ['required', Rule::enum(LoginKind::class)->only($allowed), new LoginEmailRule($contact)],
            // Keys of current access groups; an unknown or withdrawn one refuses the whole change.
            'groups' => ['nullable', 'array', function (string $attribute, mixed $keys, \Closure $fail) {
                $keys = (array) $keys;
                if (array_filter($keys, fn ($k) => ! is_string($k)) !== []
                    || AccessGroup::current()->whereIn('key', $keys)->count() !== count(array_unique($keys))) {
                    $fail('Pick access groups from the list.');
                }
            }],
            'reinstate_reason' => ['nullable', 'string', 'max:200'],
        ], ['login.required' => 'Pick a kind of log-in.', 'login.enum' => 'Pick one of the kinds of log-in shown.',
            'reinstate_reason.max' => 'Keep the reason to 200 characters.']);
        if ($validator->fails()) {
            $first = $validator->errors()->first('login') ?: $validator->errors()->first('groups') ?: $validator->errors()->first('reinstate_reason');

            return $this->panelOr($request, $contact, $first, fn () => throw new ValidationException($validator));
        }
        $new = LoginKind::from($validator->validated()['login']);

        if (! $contact->hasLogin()) {
            if ($new === LoginKind::None) {
                return $this->panelOr($request, $contact, null, fn () => redirect()->route('register.contacts.show', $contact->id));
            }
            // Elsewhere than the address they last confirmed only with a typed reason (#319, #344).
            $refusal = InviteUser::notAtConfirmedEmail($contact);
            $reason = $refusal === null ? null : trim((string) ($validator->validated()['reinstate_reason'] ?? ''));
            if ($refusal !== null && $reason === '') {
                return $this->panelOr($request, $contact, $refusal, fn () => throw ValidationException::withMessages(['login' => $refusal]));
            }
            $keys = (array) ($validator->validated()['groups'] ?? []);
            $groups = AccessGroup::current()->whereIn('key', $keys)->orderBy('name')->get()->all();

            return $this->giveLogin($request, $contact, $new, $groups, $invite, $reason);
        }
        // Groups go with a new log-in only; once it exists they are changed on the access group pages.
        if (($validator->validated()['groups'] ?? []) !== []) {
            $message = "{$contact->name} already has a log-in: change their access groups on the access group pages.";

            return $this->panelOr($request, $contact, $message, fn () => throw ValidationException::withMessages(['groups' => $message]));
        }

        try {
            DB::transaction(function () use ($contact, $new, $actor) {
                // The system admins' rows first, then the contact's: the order every guarded path uses, so
                // two system admins changing each other wait for one another instead of deadlocking.
                $admins = LastSystemAdmin::lockAdmins();
                $fresh = Contact::current()->lockForUpdate()->findOrFail($contact->id);
                $old = $fresh->login;
                if ($new === $old) {
                    return;
                }
                if ($old === LoginKind::SystemAdmin) {
                    LastSystemAdmin::guard($fresh, $admins);
                }
                $before = ['login' => $old->value];
                $after = ['login' => $new->value];
                // Someone who comes back gets a log-in as a new contact would: that clears the day they
                // left and switches the log-in back on.
                if ($old === LoginKind::LeavingUser && $new !== LoginKind::None) {
                    $before += ['left_on' => $fresh->left_on?->toDateString(), 'active' => $fresh->active];
                    $after += ['left_on' => null, 'active' => true];
                    $fresh->left_on = null;
                    $fresh->active = true;
                }
                $fresh->login = $new;
                $fresh->save();
                AuditTrail::record('core', 'login_change', $new === LoginKind::None
                    ? "{$actor->auditRef()} ended {$fresh->auditRef()}'s log-in ({$old->label()})."
                    : "{$actor->auditRef()} changed {$fresh->auditRef()}'s log-in from {$old->label()} to {$new->label()}.", $fresh,
                    $before, $after);
                // An ended log-in is in no access group.
                if ($new === LoginKind::None) {
                    $fresh->leaveAccessGroups('The log-in was ended', $actor);
                }
            }, 3);
        } catch (LastSystemAdmin|\DomainException $e) {
            // DomainException: a member of a read-only group is not made a system admin (#158).
            return $this->panelOr($request, $contact, $e->getMessage(),
                fn () => throw ValidationException::withMessages(['login' => $e->getMessage()]));
        }

        $status = $new === LoginKind::None ? "{$contact->name} has no log-in now." : "{$contact->name} is now a {$new->label()}.";

        return $this->panelOr($request, $contact, null, fn () => redirect()->route('register.contacts.show', $contact->id)->with('status', $status));
    }

    public function resetTwoStep(Request $request, int $contact, ResetTwoStep $reset): View|RedirectResponse
    {
        $contact = Contact::query()->findOrFail($contact);
        $actor = $request->user();
        abort_unless($actor->isSystemAdmin(), 403, 'Only a system admin can reset a two-step log-in.');
        abort_if($contact->is($actor), 403, 'You cannot reset your own two-step log-in.');

        $validator = WithdrawRequest::reasonValidator($request->all(), 'Give a reason for resetting this two-step log-in.');
        if ($validator->fails()) {
            return $this->panelOr($request, $contact, $validator->errors()->first('reason'), fn () => throw new ValidationException($validator));
        }

        try {
            $reset->reset($contact, $actor, trim($request->string('reason')->toString()));
        } catch (\DomainException $e) {
            return $this->panelOr($request, $contact, $e->getMessage(), fn () => throw ValidationException::withMessages(['reason' => $e->getMessage()]));
        }

        return $this->panelOr($request, $contact, null, fn () => redirect()->route('register.contacts.show', $contact->id)->with('status', "{$contact->name}'s two-step log-in was reset."));
    }

    public function switchOff(Request $request, int $contact): View|RedirectResponse
    {
        $contact = Contact::query()->findOrFail($contact);
        abort_unless($request->user()->isSystemAdmin(), 403, 'Only a system admin can switch a log-in off.');
        abort_if($contact->is($request->user()), 403, 'You cannot switch off your own log-in.');
        abort_unless($contact->hasLogin(), 422, 'This contact has no log-in to switch off.');

        $validator = WithdrawRequest::reasonValidator($request->all(), 'Give a reason for switching this log-in off.');
        if ($validator->fails()) {
            return $this->panelOr($request, $contact, $validator->errors()->first('reason'), fn () => throw new ValidationException($validator));
        }

        $reason = trim($request->string('reason')->toString());

        if ($contact->active) {
            try {
                DB::transaction(function () use ($contact, $reason, $request) {
                    // A switched-off system admin cannot sign in, so the last one stays on.
                    if ($contact->isSystemAdmin()) {
                        LastSystemAdmin::guard($contact);
                    }
                    $contact->active = false;
                    $contact->save();
                    // The typed reason is about the person: a slot of theirs, never in clear (#165).
                    AuditTrail::record('core', 'switch_off', "{$request->user()->auditRef()} switched off {$contact->auditRef()}'s log-in: {reason}", $contact,
                        ['active' => true], ['active' => false, 'reason' => '{reason}'], AuditTrail::typedSlot($reason, (int) $contact->id));
                }, 3);
            } catch (LastSystemAdmin $e) {
                $contact->refresh();

                return $this->panelOr($request, $contact, $e->getMessage(),
                    fn () => throw ValidationException::withMessages(['reason' => $e->getMessage()]));
            }
        }

        return $this->panelOr($request, $contact, null, fn () => redirect()->route('register.contacts.show', $contact->id)->with('status', "{$contact->name}'s log-in is switched off."));
    }

    public function switchOn(Request $request, int $contact): View|RedirectResponse
    {
        $contact = Contact::query()->findOrFail($contact);
        abort_unless($request->user()->isSystemAdmin(), 403, 'Only a system admin can switch a log-in on.');
        abort_if($contact->withdrawn_at !== null, 422, 'A withdrawn log-in cannot be switched on.');
        abort_unless($contact->hasLogin(), 422, 'This contact has no log-in to switch on.');

        if (! $contact->active) {
            DB::transaction(function () use ($contact, $request) {
                $contact->active = true;
                $contact->save();
                AuditTrail::record('core', 'switch_on', "{$request->user()->auditRef()} switched on {$contact->auditRef()}'s log-in.", $contact,
                    ['active' => false], ['active' => true]);
            });
        }

        return $this->panelOr($request, $contact, null, fn () => redirect()->route('register.contacts.show', $contact->id)->with('status', "{$contact->name}'s log-in is switched on."));
    }

    /**
     * Gives a contact without a log-in one of the kind, in the access groups picked, then sends the
     * invitation once the log-in has committed.
     *
     * @param  list<AccessGroup>  $groups
     */
    private function giveLogin(Request $request, Contact $contact, LoginKind $kind, array $groups, InviteUser $invite, ?string $reason): View|RedirectResponse
    {
        $inviter = $request->user();
        try {
            $user = $this->newLogin($contact, $kind, $groups, $invite, $inviter, $reason);
        } catch (\DomainException $e) {
            // An access group refused the person, for example a system admin in a group that only reads (#158).
            return $this->panelOr($request, $contact, $e->getMessage(), fn () => throw ValidationException::withMessages(['login' => $e->getMessage()]));
        }
        $sent = $invite->send($user, $inviter);

        $message = $sent
            ? "{$user->name} has a log-in as {$kind->label()}, and an invitation was sent to {$user->email}."
            : "{$user->name} has a log-in as {$kind->label()}, but the invitation could not be sent to {$user->email}. Tell them to use Forgot your password? on the log-in page.";

        return $this->panelOr($request, $user, $sent ? null : $message, fn () => redirect()->route('register.contacts.show', $user->id)->with($sent ? 'status' : 'warning', $message));
    }

    /**
     * The log-in, given in one transaction; nothing is sent yet.
     *
     * @param  list<AccessGroup>  $groups
     */
    private function newLogin(Contact $contact, LoginKind $kind, array $groups, InviteUser $invite, Contact $inviter, ?string $reason): Contact
    {
        return DB::transaction(function () use ($contact, $kind, $groups, $invite, $inviter, $reason) {
            $fresh = Contact::current()->lockForUpdate()->findOrFail($contact->id);
            if ($fresh->hasLogin()) {
                throw ValidationException::withMessages(['login' => "{$fresh->name} already has a log-in."]);
            }
            // Checked again under the lock: a removal confirmed a moment ago holds this row too.
            abort_if($fresh->isRemovalWaiting(), 422, Contact::REMOVAL_WAITING);
            $fresh->email = Str::lower(trim((string) $fresh->email));

            return $invite->giveLogin($fresh, $inviter, $kind, $groups, $reason);
        }, 3);
    }

    /** The log-in panel for an htmx request, with any problem shown in it; otherwise the page's own answer. */
    private function panelOr(Request $request, Contact $contact, ?string $error, \Closure $otherwise): View|RedirectResponse
    {
        if ($request->hasHeader('HX-Request')) {
            return view('register::contacts._login', ['contact' => $contact->refresh(), 'error' => $error]);
        }

        return $otherwise();
    }
}
