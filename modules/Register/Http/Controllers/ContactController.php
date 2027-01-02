<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Access\LoginKind;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Logins\EndLogin;
use Modules\Core\Logins\LastSystemAdmin;
use Modules\Core\Logins\LoginEmailChange;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Privacy\RemovalPanel;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Groups\Members\GroupMemberships;
use Modules\Register\Http\Requests\ContactRules;
use Modules\Register\Http\Requests\WithdrawRequest;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\Agencies;

/**
 * The Contacts pages: one record per person or organisation. The list and a contact's page, and the
 * Secretary's and Treasurer's add, edit and withdraw. The log-in controls are in ContactLoginController.
 */
class ContactController extends Controller
{
    /** The edit page and the refusal show these when a log-in email may not be moved here (ruling G3, #313). */
    public const THEIR_EMAIL = 'They have already set a password; they change their email on My details.';

    public const OWN_EMAIL = 'You change your own log-in email on My details.';

    public function __construct(private readonly Agencies $agencies) {}

    public function index(Request $request): View
    {
        [$search, $login, $group] = $this->filters($request);

        $contacts = $this->found($search, $login, $group);

        return view('register::contacts.index', [
            'contacts' => $contacts,
            'twoStepIds' => TwoStepLogin::contactIdsWithCurrent($contacts->pluck('id')),
            'search' => $search,
            'login' => $login,
            'logins' => LoginKind::cases(),
            'group' => $group,
            'groups' => AccessGroup::current()->orderBy('name')->get(),
        ]);
    }

    /** The htmx search: just the table rows. */
    public function search(Request $request): View
    {
        [$search, $login, $group] = $this->filters($request);

        $contacts = $this->found($search, $login, $group);

        return view('register::contacts._rows', ['contacts' => $contacts, 'twoStepIds' => TwoStepLogin::contactIdsWithCurrent($contacts->pluck('id'))]);
    }

    public function show(Request $request, Groups $groups, int $contact): View
    {
        $found = Contact::query()->findOrFail($contact);
        // A removed person keeps a bare page for those who see the register, so links in history still open (#76).
        if ($found->isRemoved()) {
            abort_unless(Gate::allows('view-contacts'), 404);

            return view('register::contacts.removed', ['contact' => $found]);
        }
        // A withdrawn contact is gone from the register, but its data may still be asked to go (#76).
        if ($found->withdrawn_at !== null) {
            abort_unless(Gate::allows('remove-personal-data'), 404);

            return view('register::contacts.withdrawn', ['contact' => $found, 'removalPanel' => RemovalPanel::for($found, $request->user())]);
        }
        $contact = Contact::current()->findOrFail($contact);
        // Whoever sees the register, the person themselves, or someone who looks after them.
        Gate::authorize('see-person', $contact);

        $viewer = $request->user();
        $isSelf = $contact->id === $viewer->id;
        $isCarer = $viewer->isCarerOf($contact);
        $canEdit = Gate::allows('edit-register');

        return view('register::contacts.show', [
            'contact' => $contact,
            'today' => BendDate::todayString(),
            'occupancies' => Occupancy::current()->where('contact_id', $contact->id)->with('household.lot')
                ->orderByDesc('moved_in')->orderByDesc('id')->get(),
            'owned' => LotOwner::current()->where('contact_id', $contact->id)->with('lot')
                ->orderByDesc('owned_from')->orderByDesc('id')->get(),
            'memberships' => $memberships = GroupMemberships::relation($contact)->with('group.parent')->get()->sortBy(fn ($m) => $m->group->label())->values(),
            // The groups they convene today, marked beside their memberships.
            'convenes' => $memberships->filter(fn ($m) => $groups->convenes($contact->id, $m->group))->pluck('group_id')->all(),
            'carers' => $contact->carers(),
            'children' => $contact->caredFor(),
            // The links themselves, past and present, for the Secretary and Treasurer to add, end or withdraw.
            'carerLinks' => $canEdit ? CarerLink::query()->whereNull('withdrawn_at')->where('contact_id', $contact->id)->with('carer')
                ->orderByDesc('from')->orderByDesc('id')->get() : collect(),
            'carerChoices' => $canEdit && ! $contact->isOrganisation() ? $this->carerChoices($contact) : collect(),
            'showContacts' => $showContacts = $isSelf || $isCarer || Gate::allows('view-contacts'),
            // Where at Bend they live now (homes only, not visits), for an empty postal address.
            'bendHome' => $showContacts && $contact->address === null ? Occupancy::bendHomesOf([$contact->id])->get($contact->id) : null,
            // The log-in and the notes are for staff.
            'showStaff' => Gate::allows('view-contacts'),
            'removalPanel' => RemovalPanel::for($contact, $viewer),
            // Where an agency acts as an agent today or from a later date.
            'agentFor' => $contact->isOrganisation() && Gate::allows('view-register') ? $this->agencies->currentLinks($contact) : null,
            // An organisation is not a person: it lives nowhere, joins no group, has no carers and no log-in.
            'isPerson' => ! $contact->isOrganisation(),
            // The withdraw card, as withdraw() rules: never your own contact; one with a log-in only by a system admin.
            'offersWithdraw' => ! $isSelf,
            'withdrawNeedsAdmin' => $contact->hasLogin() && ! $viewer->actsAsSystemAdmin(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('register::contacts.create', ['givesLogins' => $request->user()->actsAsSystemAdmin()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = ContactRules::validated($request, null);

        // Families have namesakes: warn once, with a link, and save on the second submit.
        if (! $request->boolean('confirm_duplicate') && $data['first_name'] !== null && $data['last_name'] !== null) {
            $namesakes = Contact::current()
                ->where('first_name', $data['first_name'])->where('last_name', $data['last_name'])
                ->orderBy('id')->get();
            if ($namesakes->isNotEmpty()) {
                return back()->withInput()->with('namesakes', $namesakes->map(fn (Contact $c) => ['id' => $c->id, 'name' => $c->name])->all());
            }
        }

        // A contact added here has no log-in; a system admin gives it one on its page.
        $contact = new Contact;
        $contact->forceFill($data);
        $contact->login = LoginKind::None;
        $contact->save();

        return redirect()->route('register.contacts.show', $contact->id)->with('status', $contact->isOrganisation()
            ? "{$contact->name} is added."
            : "{$contact->name} is added. Next: move them into a household from the lot's page, or give them a log-in below.");
    }

    public function edit(Request $request, int $contact, LoginEmailChange $emailChange, Groups $groups): View
    {
        $contact = Contact::current()->findOrFail($contact);
        abort_if($contact->isRemovalWaiting(), 422, Contact::REMOVAL_WAITING);

        // Who may move the log-in email here (ruling G3, #313; a system admin's move waits for the person, #316): null when there is no log-in.
        $emailMove = match (true) {
            ! $contact->hasLogin() => null,
            $contact->password_set_at === null => 'invitation',
            $contact->is($request->user()) => 'own',
            $request->user()->actsAsSystemAdmin() => 'admin',
            default => 'theirs',
        };

        return view('register::contacts.edit', [
            'contact' => $contact,
            'emailMove' => $emailMove,
            // Only a system admin makes a contact with a log-in an organisation, which ends the log-in (#447).
            'organisationEndsLogin' => $contact->hasLogin() && $request->user()->actsAsSystemAdmin() && ! $contact->is($request->user()),
            'waitingEmail' => $emailMove === 'admin' ? $emailChange->waitingAdminRequest($contact) : null,
            'emailRefusal' => match ($emailMove) {
                'own' => self::OWN_EMAIL,
                'theirs' => self::THEIR_EMAIL,
                default => null,
            },
            'groups' => $groups->current(),
            'memberOf' => GroupMemberships::groupIds($contact),
            // Only someone who manages every group's members sets groups here; everyone else sees them (#368).
            'canSetGroups' => $groups->mayManageAnyMembers($request->user()),
        ]);
    }

    public function update(Request $request, int $contact, ChangeLoginEmail $changeEmail, LoginEmailChange $emailChange, EndLogin $endLogin, Groups $groupsApi, GroupMemberships $groupMemberships): RedirectResponse
    {
        $contact = Contact::current()->findOrFail($contact);
        // Phones, notes and group memberships of someone being removed are not typed back in (#76).
        abort_if($contact->isRemovalWaiting(), 422, Contact::REMOVAL_WAITING);

        $data = ContactRules::validated($request, $contact);
        $groups = $request->validate([
            'groups' => ['nullable', 'array'],
            'groups.*' => ['integer', Rule::exists('groups', 'id')->whereNull('withdrawn_at')],
        ]);

        // The log-in is by email (ruling G3). A system admin may move it here while the invitation is unused.
        // Once someone has set a password the address is theirs, or an editor could take the account over:
        // only a system admin may then ask to move it, never their own, with a reason (#313). Nothing moves
        // until the person confirms it at the new address with their password (#316); both addresses hear of
        // the request. Everyone else changes their own on My details.
        // A contact that becomes an organisation loses its log-in with this save, so its email is an ordinary one (#447).
        $endsLogin = ContactRules::endsLogin($request, $contact);
        $keepsLogin = $contact->hasLogin() && ! $endsLogin;
        $newLoginEmail = null;
        $adminReason = null;
        $asked = array_key_exists('email', $data)
            && ($data['email'] === null ? $contact->email !== null : $data['email'] !== Str::lower((string) $contact->email));
        if ($keepsLogin && array_key_exists('email', $data) && ! $asked) {
            // The same address in other letters: a log-in's email changes only through ChangeLoginEmail.
            unset($data['email']);
        }
        if ($keepsLogin && $asked) {
            if ($contact->password_set_at !== null) {
                if ($contact->is($request->user())) {
                    throw ValidationException::withMessages(['email' => self::OWN_EMAIL]);
                }
                if (! $request->user()->actsAsSystemAdmin()) {
                    throw ValidationException::withMessages(['email' => self::THEIR_EMAIL]);
                }
                $adminReason = self::emailReason($request);
            }
            // Moving an unused invitation decides who gets the log-in, so it is a system admin's job like the flag.
            abort_unless($request->user()->actsAsSystemAdmin(), 403, 'Only a system admin can change the email of a contact who has a log-in.');
            // The log-in's email changes through ChangeLoginEmail, which tells the old address.
            $newLoginEmail = $data['email'];
            unset($data['email']);
        }

        // Only someone who manages every group's members sets groups here; for anyone else the ticks are ignored
        // (#368). An organisation joins no group. One it is already in may stay, or be unticked to record that it left.
        $ticked = $groupsApi->mayManageAnyMembers($request->user()) ? array_map('intval', array_unique($groups['groups'] ?? [])) : null;
        $organisationName = array_key_exists('organisation_name', $data) ? $data['organisation_name'] : $contact->organisation_name;
        if ($ticked !== null && $organisationName !== null && $organisationName !== ''
            && array_diff($ticked, GroupMemberships::groupIds($contact)) !== []) {
            throw ValidationException::withMessages(['groups' => 'An organisation cannot join a group.']);
        }

        DB::transaction(function () use ($contact, $data, $ticked, $newLoginEmail, $adminReason, $request, $changeEmail, $emailChange, $groupMemberships, $endsLogin, $endLogin) {
            if ($endsLogin) {
                $endLogin($contact, $request->user(), ' to make the contact an organisation');
            }
            if (! $contact->hasLogin() && array_key_exists('email', $data)) {
                $contact->lockWhileWithoutLogin();
            }
            // An instance save, so the audit entry keeps the before and after.
            $contact->forceFill($data);
            $contact->save();
            // The mails go out after the commit (ChangeLoginEmail, LoginEmailChange).
            if ($newLoginEmail !== null && $adminReason !== null) {
                $emailChange->requestByAdmin($contact, $newLoginEmail, $request->user(), $adminReason);
            } elseif ($newLoginEmail !== null) {
                $changeEmail($contact, $newLoginEmail, $request->user());
            }
            if ($ticked !== null) {
                $groupMemberships->sync($contact, $ticked, $request->user());
            }
        });

        // The link and the invitation go out after the commit above, so their outcome is known only now.
        if ($emailChange->linkFailed) {
            return redirect()->route('register.contacts.show', $contact->id)->with('warning', "{$contact->getAttribute('name')} is saved, but the link could not be sent to {$newLoginEmail}, so their log-in email stays {$contact->email}. Check the address and try again later.");
        }
        if ($newLoginEmail !== null && $adminReason !== null) {
            return redirect()->route('register.contacts.show', $contact->id)->with('status', "{$contact->getAttribute('name')} is saved. We mailed a link to {$newLoginEmail}: their log-in email changes once they confirm it there with their password. Until then they log in with {$contact->email}.");
        }
        if ($changeEmail->resendFailed) {
            return redirect()->route('register.contacts.show', $contact->id)->with('warning', "{$contact->name} is saved, but the invitation could not be sent to {$contact->email}. Tell them to use Forgot your password? on the log-in page.");
        }

        return redirect()->route('register.contacts.show', $contact->id)->with('status',
            "{$contact->name} is saved".($endsLogin ? ' as an organisation, and its log-in has ended.' : '.'));
    }

    public function withdraw(Request $request, int $contact): RedirectResponse
    {
        $contact = Contact::current()->findOrFail($contact);
        // Withdrawing ends the log-in, which only a system admin does, and nobody changes their own log-in.
        abort_if($contact->is($request->user()), 403, 'You cannot withdraw your own contact.');
        abort_if($contact->hasLogin() && ! $request->user()->actsAsSystemAdmin(), 403, 'Only a system admin can withdraw a contact who has a log-in.');

        $reason = WithdrawRequest::reasonFrom($request, 'Give a reason for withdrawing this contact.');

        // Withdrawing is for mistakes (typed twice), not for people who have lived or owned here.
        $today = BendDate::todayString();
        $lives = Occupancy::current()->where('contact_id', $contact->id)->notEndedBy($today)->exists();
        $owns = LotOwner::current()->where('contact_id', $contact->id)->notEndedBy($today)->exists();
        if ($lives || $owns) {
            throw ValidationException::withMessages(['reason' => 'Move them out or end the ownership first.']);
        }

        try {
            // Its group memberships go too (LeaveGroupsOnWithdrawal listens for ContactWithdrawn).
            DB::transaction(fn () => $contact->withdraw($reason), 3);
        } catch (LastSystemAdmin $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return redirect()->route('register.contacts.index')->with('status', "{$contact->name} is withdrawn.");
    }

    /** The reason a system admin gives for asking to move a log-in email (#313, #316): required, not blank. */
    private static function emailReason(Request $request): string
    {
        $message = 'Give a reason for changing their log-in email.';
        $reason = $request->validate(
            ['email_reason' => ['required', 'string', 'max:200']],
            ['email_reason.required' => $message, 'email_reason.max' => 'Keep the reason to 200 characters.'],
        )['email_reason'];
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['email_reason' => $message]);
        }

        return trim($reason);
    }

    /** @return array{0: string, 1: ?LoginKind, 2: ?AccessGroup} the search text, the log-in filter and the access-group filter */
    private function filters(Request $request): array
    {
        $login = $request->query('login');
        $group = $request->query('group');

        return [
            trim((string) $request->query('q')),
            is_string($login) ? LoginKind::tryFrom($login) : null,
            is_string($group) && $group !== '' ? AccessGroup::current()->where('key', $group)->first() : null,
        ];
    }

    /**
     * Current contacts whose name, organisation or email holds the search text, with the log-in kind and in
     * the access group if one is given, each with their access groups.
     *
     * @return Collection<int, Contact>
     */
    private function found(string $search, ?LoginKind $login, ?AccessGroup $group): Collection
    {
        $like = '%'.addcslashes(mb_strtolower($search), '\\%_').'%';

        return Contact::current()
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereRaw('LOWER(CONCAT(first_name, \' \', last_name)) LIKE ?', [$like])
                ->orWhereRaw('LOWER(CONCAT(last_name, \', \', first_name)) LIKE ?', [$like])
                ->orWhereRaw('LOWER(organisation_name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(email) LIKE ?', [$like])))
            ->when($login !== null, fn (Builder $q) => $q->where('login', $login->value))
            ->when($group !== null, fn (Builder $q) => $q->whereIn('id', AccessGroupMember::query()->current()
                ->where('access_group_id', $group->id)->select('contact_id')))
            ->with('accessGroups')
            // An organisation sorts under its own name, a person under their last name.
            ->orderByRaw("COALESCE(NULLIF(TRIM(organisation_name), ''), last_name)")->orderBy('first_name')->orderBy('id')
            ->get();
    }

    /**
     * Contacts who could look after the person: anyone current but the person and organisations.
     *
     * @return Collection<int, Contact>
     */
    private function carerChoices(Contact $contact): Collection
    {
        return Contact::offerable()->where('id', '!=', $contact->id)
            ->where(fn ($q) => $q->whereNull('organisation_name')->orWhere('organisation_name', ''))
            ->orderBy('last_name')->orderBy('first_name')->get();
    }
}
