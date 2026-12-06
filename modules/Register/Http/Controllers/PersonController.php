<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Person;

class PersonController extends Controller
{
    public function show(Request $request, int $person)
    {
        $person = Person::current()->with(['carer', 'user'])->findOrFail($person);
        Gate::authorize('see-person', $person);

        $viewer = $request->user();
        $isSelf = $person->user_id !== null && $person->user_id === $viewer->id;
        $isCarer = $viewer->person !== null && $viewer->person->withdrawn_at === null && $person->carer_person_id === $viewer->person->id;

        return view('register::people.show', [
            'person' => $person,
            'today' => now()->timezone('Australia/Sydney')->toDateString(),
            'occupancies' => Occupancy::current()->where('person_id', $person->id)->with('household.lot')
                ->orderByDesc('moved_in')->orderByDesc('id')->get(),
            'owned' => LotOwner::current()->where('person_id', $person->id)->with('lot')
                ->orderByDesc('owned_from')->orderByDesc('id')->get(),
            'memberships' => $person->memberships()->with('group.parent')->get()->sortBy(fn ($m) => $m->group->label())->values(),
            'children' => Person::current()->where('carer_person_id', $person->id)->orderBy('first_name')->get(),
            'showContacts' => $isSelf || $isCarer || Gate::allows('view-contacts'),
            'showBirthDate' => $isSelf || Gate::allows('view-birthdates'),
            'linkable' => $person->user_id === null && Gate::allows('edit-register') ? $this->linkableLogins() : collect(),
        ]);
    }

    public function create()
    {
        Gate::authorize('edit-register');

        return view('register::people.create', ['carers' => $this->carers(null)]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('edit-register');
        $data = $this->validated($request, null);

        // Families have namesakes: warn once, with a link, and save on the second submit.
        if (! $request->boolean('confirm_duplicate')) {
            $namesakes = Person::current()
                ->where('first_name', $data['first_name'])->where('last_name', $data['last_name'])
                ->orderBy('id')->get(['id', 'first_name', 'last_name']);
            if ($namesakes->isNotEmpty()) {
                return back()->withInput()->with('namesakes', $namesakes->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->name()])->all());
            }
        }

        $person = new Person;
        $person->fill($data);
        $person->save();

        return redirect("/register/people/{$person->id}")->with('status', "{$person->name()} is added. Next: move them into a household from the lot's page.");
    }

    public function edit(int $person)
    {
        Gate::authorize('edit-register');
        $person = Person::current()->findOrFail($person);

        return view('register::people.edit', [
            'person' => $person,
            'carers' => $this->carers($person),
            'groups' => Group::current()->with('parent')->get()->sortBy(fn (Group $g) => $g->label())->values(),
            'memberOf' => $person->memberships()->pluck('group_id')->all(),
        ]);
    }

    public function update(Request $request, int $person, ChangeLoginEmail $changeEmail): RedirectResponse
    {
        Gate::authorize('edit-register');
        $person = Person::current()->findOrFail($person);

        $data = $this->validated($request, $person);
        $groups = $request->validate([
            'groups' => ['nullable', 'array'],
            'groups.*' => ['integer', Rule::exists('groups', 'id')->whereNull('withdrawn_at')],
        ]);

        // The log-in is by email (ruling G3). The register may move it only while the invitation is unused:
        // once someone has set a password the address is theirs, or an editor could take the account over.
        $login = null;
        $asked = array_key_exists('email', $data)
            && ($data['email'] === null ? $person->email !== null : Str::lower($data['email']) !== Str::lower((string) $person->email));
        if ($person->user_id !== null && $asked) {
            $login = $person->user;
            $changed = $data['email'] === null || Str::lower($data['email']) !== Str::lower($login->email);
            if ($changed && $login->password_set_at !== null) {
                throw ValidationException::withMessages(['email' => 'They have already set a password; they change their email on My details.']);
            }
            if ($data['email'] === null) {
                throw ValidationException::withMessages(['email' => 'This person has a log-in, which is by email, so the email cannot be blank.']);
            }
            $data['email'] = Str::lower($data['email']);
        }

        DB::transaction(function () use ($person, $data, $groups, $login, $request, $changeEmail) {
            // An instance save, so the audit entry keeps the before and after.
            $person->fill($data);
            $person->save();
            if ($login !== null) {
                $changeEmail($login, $data['email'], $request->user());
            }
            $person->syncGroups(array_map('intval', array_unique($groups['groups'] ?? [])));
        });

        return redirect("/register/people/{$person->id}")->with('status', "{$person->name()} is saved.");
    }

    public function invite(Request $request, int $person, InviteUser $inviteUser): RedirectResponse
    {
        Gate::authorize('edit-register');
        $person = Person::current()->findOrFail($person);

        $email = Str::lower(trim((string) $person->email));
        if ($person->user_id !== null) {
            throw ValidationException::withMessages(['email' => "{$person->name()} already has a log-in."]);
        }
        if ($email === '') {
            throw ValidationException::withMessages(['email' => 'Add an email address to this person first: the log-in is by email.']);
        }
        if (Contact::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => "Another log-in already uses {$email}."]);
        }

        // The log-in and the link to it are saved together; the invitation goes out once both have committed.
        $inviter = $request->user();
        $user = DB::transaction(function () use ($person, $email, $inviteUser, $inviter) {
            $fresh = Person::current()->lockForUpdate()->findOrFail($person->id);
            if ($fresh->user_id !== null) {
                throw ValidationException::withMessages(['email' => "{$fresh->name()} already has a log-in."]);
            }

            $user = $inviteUser->create($fresh->name(), $email, AccessLevel::Neighbour, $inviter);
            $fresh->user_id = $user->id;
            $fresh->save();

            return $user;
        }, 3);
        $sent = $inviteUser->send($user, $inviter);

        return redirect("/register/people/{$person->id}")->with(
            $sent ? 'status' : 'warning',
            $sent
                ? "A log-in was created and an invitation sent to {$email}."
                : "A log-in was created, but the invitation could not be sent to {$email}. Use Send a new password link on the Log-ins page."
        );
    }

    /** Links a log-in that already exists (an officer's, say) to this person (ruling 3). */
    public function linkLogin(Request $request, int $person): RedirectResponse
    {
        Gate::authorize('edit-register');
        $person = Person::current()->findOrFail($person);

        $data = $request->validate(['user_id' => ['required', 'integer']], [
            'user_id.required' => 'Choose the log-in to link.',
            'user_id.integer' => 'Choose the log-in to link.',
        ]);
        $taken = 'That log-in already belongs to someone in the register.';

        try {
            $login = DB::transaction(function () use ($person, $data, $taken) {
                $fresh = Person::current()->lockForUpdate()->findOrFail($person->id);
                if ($fresh->user_id !== null) {
                    throw ValidationException::withMessages(['user_id' => "{$fresh->name()} already has a log-in."]);
                }
                $login = Contact::query()->whereKey($data['user_id'])->where('active', true)->whereNull('withdrawn_at')->first();
                if ($login === null) {
                    throw ValidationException::withMessages(['user_id' => 'Choose a log-in that is switched on.']);
                }
                // Withdrawn people keep their link too: people.user_id is unique.
                if (Person::query()->where('user_id', $login->id)->exists()) {
                    throw ValidationException::withMessages(['user_id' => $taken]);
                }

                $fresh->user_id = $login->id;
                $fresh->save();

                return $login;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['user_id' => $taken]);
        }

        return redirect("/register/people/{$person->id}")->with('status', "{$person->name()} is now linked to the log-in {$login->email}.");
    }

    public function withdraw(Request $request, int $person): RedirectResponse
    {
        Gate::authorize('edit-register');
        $person = Person::current()->findOrFail($person);

        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => 'Give a reason for withdrawing this person.']);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for withdrawing this person.']);
        }

        // Withdrawing is for mistakes (typed twice), not for people who have lived or owned here.
        $today = now()->timezone('Australia/Sydney')->toDateString();
        $notEnded = fn ($column) => fn ($q) => $q->whereNull($column)->orWhere($column, '>', $today);
        $lives = Occupancy::current()->where('person_id', $person->id)->where($notEnded('moved_out'))->exists();
        $owns = LotOwner::current()->where('person_id', $person->id)->where($notEnded('owned_to'))->exists();
        if ($lives || $owns) {
            throw ValidationException::withMessages(['reason' => 'Move them out or end the ownership first.']);
        }

        if ($person->user_id !== null && $person->user?->active) {
            throw ValidationException::withMessages(['reason' => 'Switch off their log-in on the Log-ins page first.']);
        }

        DB::transaction(function () use ($person, $reason) {
            foreach ($person->memberships()->get() as $membership) {
                $membership->withdraw("Person withdrawn: {$reason}");
            }
            $person->withdraw($reason);
        });

        return redirect('/register')->with('status', "{$person->name()} is withdrawn.");
    }

    /**
     * Log-ins that are switched on and that no person (current or withdrawn) links to.
     *
     * @return Collection<int, Contact>
     */
    private function linkableLogins()
    {
        return Contact::query()->where('active', true)->whereNull('withdrawn_at')
            ->whereNotIn('id', Person::query()->whereNotNull('user_id')->select('user_id'))
            ->orderBy('name')->get();
    }

    /**
     * @return Collection<int, Person>
     */
    private function carers(?Person $except)
    {
        return Person::current()->when($except, fn ($q) => $q->where('id', '!=', $except->id))
            ->orderBy('last_name')->orderBy('first_name')->get();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Person $person): array
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'postal_address' => ['nullable', 'string', 'max:500'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'carer_person_id' => ['nullable', Rule::exists('people', 'id')->whereNull('withdrawn_at'), Rule::notIn([$person?->id])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'first_name.required' => 'A first name is needed.',
            'last_name.required' => 'A last name is needed.',
            'email.email' => 'Give a valid email address.',
            'birth_date.date_format' => 'Give the birth date as year-month-day.',
            'birth_date.before_or_equal' => 'A birth date cannot be in the future.',
            'carer_person_id.not_in' => 'A person cannot be looked after by themselves.',
        ]);

        $out = [];
        foreach (['first_name', 'last_name'] as $key) {
            $out[$key] = trim($data[$key]);
        }
        // An edit leaves alone any field the form did not send.
        foreach (['email', 'phone', 'postal_address', 'birth_date', 'notes'] as $key) {
            if ($person !== null && ! $request->exists($key)) {
                continue;
            }
            $value = trim((string) ($data[$key] ?? ''));
            $out[$key] = $value === '' ? null : $value;
        }
        if ($person === null || $request->exists('carer_person_id')) {
            $out['carer_person_id'] = empty($data['carer_person_id']) ? null : (int) $data['carer_person_id'];
        }

        if ($out['first_name'] === '' || $out['last_name'] === '') {
            throw ValidationException::withMessages(['first_name' => 'First and last name are needed.']);
        }

        return $out;
    }
}
