<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Logins\LastSystemAdmin;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Privacy\RemovalPanel;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Group;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\Agencies;
use Modules\Register\Register\GroupMemberships;

/**
 * The Contacts pages: one record per person or organisation. The list and a contact's page, and the
 * Secretary's and Treasurer's add, edit and withdraw. The log-in controls are in ContactLoginController.
 */
class ContactController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('view-contacts');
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
    public function search(Request $request)
    {
        Gate::authorize('view-contacts');
        [$search, $login, $group] = $this->filters($request);

        $contacts = $this->found($search, $login, $group);

        return view('register::contacts._rows', ['contacts' => $contacts, 'twoStepIds' => TwoStepLogin::contactIdsWithCurrent($contacts->pluck('id'))]);
    }

    public function show(Request $request, int $contact)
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
            'today' => now()->timezone('Australia/Sydney')->toDateString(),
            'occupancies' => Occupancy::current()->where('contact_id', $contact->id)->with('household.lot')
                ->orderByDesc('moved_in')->orderByDesc('id')->get(),
            'owned' => LotOwner::current()->where('contact_id', $contact->id)->with('lot')
                ->orderByDesc('owned_from')->orderByDesc('id')->get(),
            'memberships' => GroupMemberships::relation($contact)->with('group.parent')->get()->sortBy(fn ($m) => $m->group->label())->values(),
            'carers' => $contact->carers(),
            'children' => $contact->caredFor(),
            // The links themselves, past and present, for the Secretary and Treasurer to add, end or withdraw.
            'carerLinks' => $canEdit ? CarerLink::query()->whereNull('withdrawn_at')->where('contact_id', $contact->id)->with('carer')
                ->orderByDesc('from')->orderByDesc('id')->get() : collect(),
            'carerChoices' => $canEdit && ! $contact->isOrganisation() ? $this->carerChoices($contact) : collect(),
            'showContacts' => $isSelf || $isCarer || Gate::allows('view-contacts'),
            // The log-in and the notes are for staff.
            'showStaff' => Gate::allows('view-contacts'),
            'removalPanel' => RemovalPanel::for($contact, $viewer),
            // Where an agency acts as an agent today or from a later date.
            'agentFor' => $contact->isOrganisation() && Gate::allows('view-register') ? app(Agencies::class)->currentLinks($contact) : null,
        ]);
    }

    public function create()
    {
        Gate::authorize('edit-register');

        return view('register::contacts.create');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('edit-register');
        $data = $this->validated($request, null);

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

        return redirect("/contacts/{$contact->id}")->with('status', $contact->isOrganisation()
            ? "{$contact->name} is added."
            : "{$contact->name} is added. Next: move them into a household from the lot's page, or give them a log-in below.");
    }

    public function edit(int $contact)
    {
        Gate::authorize('edit-register');
        $contact = Contact::current()->findOrFail($contact);
        abort_if($contact->isRemovalWaiting(), 422, Contact::REMOVAL_WAITING);

        return view('register::contacts.edit', [
            'contact' => $contact,
            'groups' => Group::current()->with('parent')->get()->sortBy(fn (Group $g) => $g->label())->values(),
            'memberOf' => GroupMemberships::relation($contact)->pluck('group_id')->all(),
        ]);
    }

    public function update(Request $request, int $contact, ChangeLoginEmail $changeEmail): RedirectResponse
    {
        Gate::authorize('edit-register');
        $contact = Contact::current()->findOrFail($contact);
        // Phones, notes and group memberships of someone being removed are not typed back in (#76).
        abort_if($contact->isRemovalWaiting(), 422, Contact::REMOVAL_WAITING);

        $data = $this->validated($request, $contact);
        $groups = $request->validate([
            'groups' => ['nullable', 'array'],
            'groups.*' => ['integer', Rule::exists('groups', 'id')->whereNull('withdrawn_at')],
        ]);

        // The log-in is by email (ruling G3). It may be moved here only while the invitation is unused:
        // once someone has set a password the address is theirs, or an editor could take the account over.
        $newLoginEmail = null;
        $asked = array_key_exists('email', $data)
            && ($data['email'] === null ? $contact->email !== null : $data['email'] !== Str::lower((string) $contact->email));
        if ($contact->hasLogin() && array_key_exists('email', $data) && ! $asked) {
            // The same address in other letters: a log-in's email changes only through ChangeLoginEmail.
            unset($data['email']);
        }
        if ($contact->hasLogin() && $asked) {
            if ($contact->password_set_at !== null) {
                throw ValidationException::withMessages(['email' => 'They have already set a password; they change their email on My details.']);
            }
            // Moving an unused invitation decides who gets the log-in, so it is a system admin's job like the flag.
            abort_unless($request->user()->isSystemAdmin(), 403, 'Only a system admin can change the email of a contact who has a log-in.');
            // The log-in's email changes through ChangeLoginEmail, which tells the old address.
            $newLoginEmail = $data['email'];
            unset($data['email']);
        }

        // An organisation joins no group. One it is already in may stay, or be unticked to record that it left.
        $ticked = array_map('intval', array_unique($groups['groups'] ?? []));
        $organisationName = array_key_exists('organisation_name', $data) ? $data['organisation_name'] : $contact->organisation_name;
        if ($organisationName !== null && $organisationName !== ''
            && array_diff($ticked, GroupMemberships::relation($contact)->pluck('group_id')->all()) !== []) {
            throw ValidationException::withMessages(['groups' => 'An organisation cannot join a group.']);
        }

        DB::transaction(function () use ($contact, $data, $ticked, $newLoginEmail, $request, $changeEmail) {
            // An instance save, so the audit entry keeps the before and after.
            $contact->forceFill($data);
            $contact->save();
            if ($newLoginEmail !== null) {
                $changeEmail($contact, $newLoginEmail, $request->user());
            }
            GroupMemberships::sync($contact, $ticked);
        });

        // The invitation goes out after the commit above, so its outcome is known only now.
        if ($changeEmail->resendFailed) {
            return redirect("/contacts/{$contact->id}")->with('warning', "{$contact->name} is saved, but the invitation could not be sent to {$contact->email}. Tell them to use Forgot your password? on the log-in page.");
        }

        return redirect("/contacts/{$contact->id}")->with('status', "{$contact->name} is saved.");
    }

    public function withdraw(Request $request, int $contact): RedirectResponse
    {
        Gate::authorize('edit-register');
        $contact = Contact::current()->findOrFail($contact);
        // Withdrawing ends the log-in, which only a system admin does, and nobody changes their own log-in.
        abort_if($contact->is($request->user()), 403, 'You cannot withdraw your own contact.');
        abort_if($contact->hasLogin() && ! $request->user()->isSystemAdmin(), 403, 'Only a system admin can withdraw a contact who has a log-in.');

        $message = 'Give a reason for withdrawing this contact.';
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => $message]);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => $message]);
        }

        // Withdrawing is for mistakes (typed twice), not for people who have lived or owned here.
        $today = now()->timezone('Australia/Sydney')->toDateString();
        $notEnded = fn ($column) => fn ($q) => $q->whereNull($column)->orWhere($column, '>', $today);
        $lives = Occupancy::current()->where('contact_id', $contact->id)->where($notEnded('moved_out'))->exists();
        $owns = LotOwner::current()->where('contact_id', $contact->id)->where($notEnded('owned_to'))->exists();
        if ($lives || $owns) {
            throw ValidationException::withMessages(['reason' => 'Move them out or end the ownership first.']);
        }

        try {
            DB::transaction(function () use ($contact, $reason) {
                foreach (GroupMemberships::relation($contact)->get() as $membership) {
                    $membership->withdraw("Person withdrawn: {$reason}");
                }
                $contact->withdraw($reason);
            }, 3);
        } catch (LastSystemAdmin $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return redirect('/contacts')->with('status', "{$contact->name} is withdrawn.");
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

    /** Whether the contact has an unwithdrawn ownership that has not ended. */
    private function ownsALot(Contact $contact): bool
    {
        $today = now()->timezone('Australia/Sydney')->toDateString();

        return LotOwner::current()->where('contact_id', $contact->id)
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $today))->exists();
    }

    /** Why the person cannot become an organisation: a carer link that has not ended, or a stay that has not. */
    private function organisationProblem(Contact $contact): ?string
    {
        $today = now()->timezone('Australia/Sydney')->toDateString();
        $notEnded = fn (string $column) => fn ($q) => $q->whereNull($column)->orWhere($column, '>', $today);

        $linked = CarerLink::query()->whereNull('withdrawn_at')->where($notEnded('to'))
            ->where(fn ($q) => $q->where('contact_id', $contact->id)->orWhere('carer_contact_id', $contact->id))
            ->exists();
        if ($linked) {
            return 'This contact has a carer or looks after someone, so it cannot be an organisation: end those links first, or add the organisation as a contact of its own.';
        }
        if (Occupancy::current()->where('contact_id', $contact->id)->where($notEnded('moved_out'))->exists()) {
            return 'This contact lives on a lot, so it cannot be an organisation: move them out first, or add the organisation as a contact of its own.';
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Contact $contact): array
    {
        // An organisation, such as an agency, may have no contact person; a person needs both names. So does an
        // organisation that owns a lot today: its invoices go to that person.
        $organisation = $request->exists('organisation_name')
            ? trim((string) $request->input('organisation_name')) !== ''
            : (bool) $contact?->isOrganisation();
        $namesOptional = $organisation && ! ($contact !== null && $this->ownsALot($contact));
        $nameRule = $namesOptional ? 'nullable' : 'required';
        $data = $request->validate([
            'organisation_name' => ['nullable', 'string', 'max:120', function (string $attribute, mixed $value, Closure $fail) use ($contact) {
                // The person behind an organisation logs in as themselves, so a contact with a log-in is never one.
                if (trim((string) $value) !== '' && $contact?->hasLogin()) {
                    $fail('A contact with a log-in cannot be an organisation: add the organisation as a contact of its own.');

                    return;
                }
                // An organisation never lives on a lot and has no carers, so a person who does cannot become one.
                if (trim((string) $value) !== '' && $contact !== null && ! $contact->isOrganisation()) {
                    $problem = $this->organisationProblem($contact);
                    if ($problem !== null) {
                        $fail($problem);
                    }
                }
            }],
            'first_name' => [$nameRule, 'string', 'max:100'],
            'last_name' => [$nameRule, 'string', 'max:100'],
            // Contacts without a log-in may share an email; a log-in's email changes through ChangeLoginEmail.
            'email' => ['nullable', 'email', 'max:255', new LoginEmailRule($contact)],
            'phone' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'address_for_service' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'first_name.required' => 'A first name is needed.',
            'last_name.required' => 'A last name is needed.',
            'email.email' => 'Give a valid email address.',
        ]);

        $out = [];
        foreach (['first_name', 'last_name'] as $key) {
            $value = trim((string) ($data[$key] ?? ''));
            $out[$key] = $namesOptional && $value === '' ? null : $value;
        }
        // An edit leaves alone any field the form did not send.
        foreach (['organisation_name', 'email', 'phone', 'mobile', 'address', 'address_for_service', 'notes'] as $key) {
            if ($contact !== null && ! $request->exists($key)) {
                continue;
            }
            $value = trim((string) ($data[$key] ?? ''));
            // Emails are kept in lower case, as log-ins are.
            $out[$key] = $value === '' ? null : ($key === 'email' ? Str::lower($value) : $value);
        }

        if (! $namesOptional && ($out['first_name'] === '' || $out['last_name'] === '')) {
            throw ValidationException::withMessages(['first_name' => 'First and last name are needed.']);
        }

        return $out;
    }
}
