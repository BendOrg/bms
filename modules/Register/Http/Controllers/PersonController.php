<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Group;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;

class PersonController extends Controller
{
    public function show(Request $request, int $person)
    {
        $person = Contact::current()->findOrFail($person);
        Gate::authorize('see-person', $person);

        $viewer = $request->user();
        $isSelf = $person->id === $viewer->id;
        $isCarer = $viewer->isCarerOf($person);
        $canEdit = Gate::allows('edit-register');

        return view('register::people.show', [
            'person' => $person,
            'today' => now()->timezone('Australia/Sydney')->toDateString(),
            'occupancies' => Occupancy::current()->where('contact_id', $person->id)->with('household.lot')
                ->orderByDesc('moved_in')->orderByDesc('id')->get(),
            'owned' => LotOwner::current()->where('contact_id', $person->id)->with('lot')
                ->orderByDesc('owned_from')->orderByDesc('id')->get(),
            'memberships' => $person->memberships()->with('group.parent')->get()->sortBy(fn ($m) => $m->group->label())->values(),
            'carers' => $person->carers(),
            'children' => $person->caredFor(),
            // The links themselves, past and present, for the Secretary and Treasurer to add, end or withdraw.
            'carerLinks' => $canEdit ? CarerLink::query()->whereNull('withdrawn_at')->where('contact_id', $person->id)->with('carer')
                ->orderByDesc('from')->orderByDesc('id')->get() : collect(),
            'carerChoices' => $canEdit && ! $person->isOrganisation() ? $this->carerChoices($person) : collect(),
            'showContacts' => $isSelf || $isCarer || Gate::allows('view-contacts'),
            'showBirthDate' => $isSelf || Gate::allows('view-birthdates'),
        ]);
    }

    public function create()
    {
        Gate::authorize('edit-register');

        return view('register::people.create');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('edit-register');
        $data = $this->validated($request, null);

        // Families have namesakes: warn once, with a link, and save on the second submit.
        if (! $request->boolean('confirm_duplicate')) {
            $namesakes = Contact::current()
                ->where('first_name', $data['first_name'])->where('last_name', $data['last_name'])
                ->orderBy('id')->get(['id', 'first_name', 'last_name']);
            if ($namesakes->isNotEmpty()) {
                return back()->withInput()->with('namesakes', $namesakes->map(fn (Contact $p) => ['id' => $p->id, 'name' => $p->name])->all());
            }
        }

        // A contact added here has no log-in until they are invited.
        $person = new Contact;
        $person->forceFill($data);
        $person->access_level = AccessLevel::None;
        $person->save();

        return redirect("/register/people/{$person->id}")->with('status', "{$person->name} is added. Next: move them into a household from the lot's page.");
    }

    public function edit(int $person)
    {
        Gate::authorize('edit-register');
        $person = Contact::current()->findOrFail($person);

        return view('register::people.edit', [
            'person' => $person,
            'groups' => Group::current()->with('parent')->get()->sortBy(fn (Group $g) => $g->label())->values(),
            'memberOf' => $person->memberships()->pluck('group_id')->all(),
        ]);
    }

    public function update(Request $request, int $person, ChangeLoginEmail $changeEmail): RedirectResponse
    {
        Gate::authorize('edit-register');
        $person = Contact::current()->findOrFail($person);

        $data = $this->validated($request, $person);
        $groups = $request->validate([
            'groups' => ['nullable', 'array'],
            'groups.*' => ['integer', Rule::exists('groups', 'id')->whereNull('withdrawn_at')],
        ]);

        // The log-in is by email (ruling G3). The register may move it only while the invitation is unused:
        // once someone has set a password the address is theirs, or an editor could take the account over.
        $newLoginEmail = null;
        $asked = array_key_exists('email', $data)
            && ($data['email'] === null ? $person->email !== null : $data['email'] !== Str::lower((string) $person->email));
        if ($person->hasLogin() && array_key_exists('email', $data) && ! $asked) {
            // The same address in other letters: a log-in's email changes only through ChangeLoginEmail.
            unset($data['email']);
        }
        if ($person->hasLogin() && $asked) {
            if ($person->password_set_at !== null) {
                throw ValidationException::withMessages(['email' => 'They have already set a password; they change their email on My details.']);
            }
            // The log-in's email changes through ChangeLoginEmail, which tells the old address.
            $newLoginEmail = $data['email'];
            unset($data['email']);
        }

        DB::transaction(function () use ($person, $data, $groups, $newLoginEmail, $request, $changeEmail) {
            // An instance save, so the audit entry keeps the before and after.
            $person->forceFill($data);
            $person->save();
            if ($newLoginEmail !== null) {
                $changeEmail($person, $newLoginEmail, $request->user());
            }
            $person->syncGroups(array_map('intval', array_unique($groups['groups'] ?? [])));
        });

        return redirect("/register/people/{$person->id}")->with('status', "{$person->name} is saved.");
    }

    /** Gives this contact a log-in at the Neighbour level and sends the invitation. */
    public function invite(Request $request, int $person, InviteUser $inviteUser): RedirectResponse
    {
        Gate::authorize('edit-register');
        $person = Contact::current()->findOrFail($person);

        if ($person->isOrganisation()) {
            throw ValidationException::withMessages(['email' => 'An organisation contact cannot have a log-in.']);
        }
        $email = Str::lower(trim((string) $person->email));
        if ($person->access_level !== AccessLevel::None) {
            throw ValidationException::withMessages(['email' => "{$person->name} already has a log-in."]);
        }
        if ($email === '') {
            throw ValidationException::withMessages(['email' => 'Add an email address to this person first: the log-in is by email.']);
        }
        if (LoginEmailRule::loginWithEmail($email, $person->id) !== null) {
            throw ValidationException::withMessages(['email' => "Another log-in already uses {$email}."]);
        }

        // The invitation goes out once the log-in has committed.
        $inviter = $request->user();
        $user = DB::transaction(function () use ($person, $email, $inviteUser, $inviter) {
            $fresh = Contact::current()->lockForUpdate()->findOrFail($person->id);
            if ($fresh->access_level !== AccessLevel::None) {
                throw ValidationException::withMessages(['email' => "{$fresh->name} already has a log-in."]);
            }
            $fresh->email = $email;

            return $inviteUser->giveLogin($fresh, AccessLevel::Neighbour, $inviter);
        }, 3);
        $sent = $inviteUser->send($user, $inviter);

        return redirect("/register/people/{$person->id}")->with(
            $sent ? 'status' : 'warning',
            $sent
                ? "A log-in was created and an invitation sent to {$email}."
                : "A log-in was created, but the invitation could not be sent to {$email}. Use Send a new password link on the Log-ins page."
        );
    }

    public function withdraw(Request $request, int $person): RedirectResponse
    {
        Gate::authorize('edit-register');
        $person = Contact::current()->findOrFail($person);

        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => 'Give a reason for withdrawing this person.']);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for withdrawing this person.']);
        }

        // Withdrawing is for mistakes (typed twice), not for people who have lived or owned here.
        $today = now()->timezone('Australia/Sydney')->toDateString();
        $notEnded = fn ($column) => fn ($q) => $q->whereNull($column)->orWhere($column, '>', $today);
        $lives = Occupancy::current()->where('contact_id', $person->id)->where($notEnded('moved_out'))->exists();
        $owns = LotOwner::current()->where('contact_id', $person->id)->where($notEnded('owned_to'))->exists();
        if ($lives || $owns) {
            throw ValidationException::withMessages(['reason' => 'Move them out or end the ownership first.']);
        }

        if ($person->access_level !== AccessLevel::None && $person->active) {
            throw ValidationException::withMessages(['reason' => 'Switch off their log-in on the Log-ins page first.']);
        }

        DB::transaction(function () use ($person, $reason) {
            foreach ($person->memberships()->get() as $membership) {
                $membership->withdraw("Person withdrawn: {$reason}");
            }
            $person->withdraw($reason);
        });

        return redirect('/register')->with('status', "{$person->name} is withdrawn.");
    }

    /**
     * Contacts who could look after the person: anyone current but the person and organisations.
     *
     * @return Collection<int, Contact>
     */
    private function carerChoices(Contact $person)
    {
        return Contact::current()->where('id', '!=', $person->id)
            ->where(fn ($q) => $q->whereNull('organisation_name')->orWhere('organisation_name', ''))
            ->orderBy('last_name')->orderBy('first_name')->get();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Contact $person): array
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            // Contacts without a log-in may share an email; a log-in's email changes through ChangeLoginEmail.
            'email' => ['nullable', 'email', 'max:255', new LoginEmailRule($person)],
            'phone' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'first_name.required' => 'A first name is needed.',
            'last_name.required' => 'A last name is needed.',
            'email.email' => 'Give a valid email address.',
            'birth_date.date_format' => 'Give the birth date as year-month-day.',
            'birth_date.before_or_equal' => 'A birth date cannot be in the future.',
        ]);

        $out = [];
        foreach (['first_name', 'last_name'] as $key) {
            $out[$key] = trim($data[$key]);
        }
        // An edit leaves alone any field the form did not send.
        foreach (['email', 'phone', 'mobile', 'address', 'birth_date', 'notes'] as $key) {
            if ($person !== null && ! $request->exists($key)) {
                continue;
            }
            $value = trim((string) ($data[$key] ?? ''));
            // Emails are kept in lower case, as log-ins are.
            $out[$key] = $value === '' ? null : ($key === 'email' ? Str::lower($value) : $value);
        }

        if ($out['first_name'] === '' || $out['last_name'] === '') {
            throw ValidationException::withMessages(['first_name' => 'First and last name are needed.']);
        }

        return $out;
    }
}
