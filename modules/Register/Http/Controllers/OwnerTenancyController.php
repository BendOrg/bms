<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Security\SecurityConfig;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Register\Agencies;
use Modules\Register\Register\Moves;
use Modules\Register\Register\OwnerTenancies;
use Modules\Register\Register\RoleHelp;

/**
 * An owner keeps the tenancy records of their own lot: moves a person in (email first) in any role,
 * moves one out, changes their managing agent and withdraws a stay. Every change is logged for the Admin
 * Team. An owner learns as little as possible about people already in BMS: for a known email only the
 * name and address for service, read-only, and nothing at all when the answer is no.
 */
class OwnerTenancyController extends Controller
{
    public const REFUSED = "We can't add this person here. Ask the Admin Team.";

    public const TOO_MANY = 'Too many look-ups today. Try again tomorrow, or ask the Admin Team.';

    /** How each role reads after "as" in the move-in message. */
    private const ROLE_PHRASES = [
        'tenant' => 'a tenant',
        'family' => 'family or partner',
        'visitor' => 'a visitor',
        'house_sitter' => 'a house-sitter',
        'other' => 'other',
    ];

    /** The roles an owner may give someone moving in: anything but owner. */
    public const OWNER_ROLES = ['tenant', 'family', 'visitor', 'house_sitter', 'other'];

    private const DAY = 86400;

    public function __construct(private readonly Moves $moves, private readonly OwnerTenancies $owners) {}

    /** Step 1: the email of the person moving in. */
    public function create(int $lot): View
    {
        $lot = $this->lot($lot);
        $this->households($lot);

        return view('register::owner.email', ['lot' => $lot]);
    }

    /** Step 1 posted: look the email up, counted towards the day's limit, and show step 2. */
    public function lookup(Request $request, int $lot): View
    {
        $lot = $this->lot($lot);
        $households = $this->households($lot);
        $email = $this->email($request, $lot);
        $owner = $this->owner();

        $this->countLookUp($lot, $owner);

        $person = $this->findByEmail($email);
        if ($person === false || ($person !== null && $this->refusal($person, $lot, $households->count() === 1 ? $households->first() : null))) {
            $this->refuse($lot, $owner);
        }
        if ($person !== null) {
            OwnerChange::record($lot, $owner, 'looked_up', null, $person);
        }

        return $this->details($lot, $households, $email, $person, []);
    }

    /** Step 2 posted. The look-up is run again: nothing from step 1 is taken on trust. */
    public function store(Request $request, int $lot): View|RedirectResponse
    {
        $lot = $this->lot($lot);
        $households = $this->households($lot);
        $email = $this->email($request, $lot);
        $owner = $this->owner();
        $latest = $this->moves->latestMoveIn();
        // An owner records stays from the day they became owner on: earlier ones are the officers' (#183).
        $since = $this->owners->ownershipOf($owner, $lot)?->owned_from ?? abort(403);

        $known = $this->findByEmail($email);
        if ($known === false) {
            $this->refuse($lot, $owner, true);
        }
        $validator = Validator::make($request->all(), [
            'household_id' => $households->count() === 1 ? ['nullable'] : ['required', 'integer', Rule::in($households->pluck('id')->all())],
            'role' => ['required', Rule::in(self::OWNER_ROLES)],
            'moved_in' => ['required', 'date_format:Y-m-d', "after_or_equal:{$since->toDateString()}", "before_or_equal:{$latest}"],
            'expected_until' => ['nullable', 'required_if:role,visitor,house_sitter', 'date_format:Y-m-d', 'after_or_equal:moved_in'],
            // A listed agency's id; Moves checks it is on the list.
            'household_agency' => ['nullable', 'string', 'max:20'],
            ...($known === null ? [
                'first_name' => ['required', 'string', 'max:100'],
                'last_name' => ['required', 'string', 'max:100'],
                'address_for_service' => ['nullable', 'string', 'max:500'],
            ] : []),
        ], [
            'household_id.required' => 'Choose the household.',
            'household_id.integer' => 'Choose the household.',
            'household_id.in' => 'Choose the household.',
            'role.required' => 'Choose how they will live here.',
            'role.in' => 'Choose how they will live here.',
            'first_name.required' => 'Give a first name.',
            'last_name.required' => 'Give a last name.',
            'moved_in.required' => 'Give the moving-in date as year-month-day.',
            'moved_in.date_format' => 'Give the moving-in date as year-month-day.',
            'moved_in.before_or_equal' => 'The moving-in date can be at most a year from today ('.$latest.').',
            'moved_in.after_or_equal' => 'The moving-in date cannot be before you became owner of this lot ('.$since->format('j M Y').'). Ask the Admin Team to record an earlier move.',
            'expected_until.required_if' => 'A visitor or house-sitter needs an expected end date.',
            'expected_until.date_format' => 'Give the date as year-month-day.',
            'expected_until.after_or_equal' => 'The expected end cannot be before the moving-in date.',
        ]);
        $household = $households->count() === 1 ? $households->first()
            : $households->firstWhere('id', (int) ($validator->errors()->has('household_id') ? 0 : $request->input('household_id')));

        // A known person this owner may not move in is refused before anything about them is shown again.
        if ($known !== null && $this->refusal($known, $lot, $household)) {
            $this->refuse($lot, $owner, true);
        }
        if ($validator->fails()) {
            return $this->again($lot, $households, $email, $known, $request, $validator->errors()->all());
        }
        $data = $validator->validated();
        if ($this->moves->settingErrorFor($data['moved_in']) !== null) {
            // details() shows the setting message itself, so it is not passed as a form error as well.
            return $this->again($lot, $households, $email, $known, $request, []);
        }

        $moveIn = [
            'role' => $data['role'],
            'moved_in' => $data['moved_in'],
            'expected_until' => $data['expected_until'] ?? null,
            'household_agency' => $data['household_agency'] ?? null,
        ];

        try {
            $occupancy = DB::transaction(function () use ($email, $lot, $owner, $household, $moveIn, $data) {
                // Two owners posting the same new email at once: the second waits here, then finds the first's contact.
                Contact::query()->where('email', $email)->lockForUpdate()->get();
                $person = $this->findByEmail($email);
                if ($person === false || ($person !== null && $this->refusal($person, $lot, $household))) {
                    return null;
                }
                // Nobody has the email any more, and the names were not asked for: the ordinary refusal.
                if ($person === null && ! isset($data['first_name'], $data['last_name'])) {
                    return null;
                }
                $moveIn += $person === null
                    ? ['first_name' => $data['first_name'], 'last_name' => $data['last_name'], 'email' => $email, 'phone' => null,
                        'address_for_service' => $data['address_for_service'] ?? null]
                    : ['contact_id' => $person->id];

                [$occupancy] = $this->moves->moveIn($household, $moveIn, false);
                OwnerChange::record($lot, $owner, 'moved_in', $occupancy, $occupancy->contact);
                // A managing agent picked on the way in is a change to the household of its own.
                if (trim((string) ($moveIn['household_agency'] ?? '')) !== '') {
                    $agency = HouseholdAgent::current()->where('household_id', $household->id)
                        ->whereDate('applies_from', $moveIn['moved_in'])->with('agency')->sole()->agency;
                    OwnerChange::record($lot, $owner, 'managing_agent', null, $agency, $household);
                }

                return $occupancy;
            }, 3);
        } catch (ValidationException $e) {
            // The setting check may speak; anything else (such as a home elsewhere) would name other households.
            if (isset($e->errors()['setting'])) {
                return $this->again($lot, $households, $email, $known, $request, []);
            }
            // Only the household's own agent message may speak: it names nobody else.
            if (isset($e->errors()['household_agency'])) {
                return $this->again($lot, $households, $email, $known, $request, $e->errors()['household_agency']);
            }
            $occupancy = null;
        }

        if ($occupancy === null) {
            $this->refuse($lot, $owner, true);
        }

        return redirect("/register/lots/{$lot->id}")->with('status', "{$occupancy->contact->name} now lives in {$household->label}, as ".(self::ROLE_PHRASES[$occupancy->role] ?? 'other').'.');
    }

    public function moveOutForm(int $lot, int $occupancy): View
    {
        $lot = $this->lot($lot);
        $stay = $this->leavingStay($lot, $occupancy);

        return view('register::owner.move-out', ['lot' => $lot, 'occupancy' => $stay, 'today' => $this->moves->today()]);
    }

    public function moveOut(Request $request, int $lot, int $occupancy): RedirectResponse
    {
        $lot = $this->lot($lot);
        $stay = $this->leavingStay($lot, $occupancy);
        $today = $this->moves->today();
        $movedIn = $stay->moved_in->toDateString();

        $data = $request->validate([
            'moved_out' => ['required', 'date_format:Y-m-d', "after_or_equal:{$movedIn}", "before_or_equal:{$today}"],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'moved_out.required' => 'Give the moving-out date as year-month-day.',
            'moved_out.date_format' => 'Give the moving-out date as year-month-day.',
            'moved_out.after_or_equal' => 'The moving-out date is before the day they moved in ('.$movedIn.').',
            'moved_out.before_or_equal' => 'The moving-out date cannot be after today ('.$today.').',
        ]);

        $owner = $this->owner();
        DB::transaction(function () use ($stay, $data, $lot, $owner) {
            [$fresh] = $this->moves->moveOut($stay->id, $data['moved_out'], $data['notes'] ?? null);
            OwnerChange::record($lot, $owner, 'moved_out', $fresh, $stay->contact);
        }, 3);

        return redirect("/register/lots/{$lot->id}")->with('status', "{$stay->contact->name} has moved out.");
    }

    /**
     * A stay on the lot that began during the owner's ownership and has not ended, without a final account,
     * and not another current owner's own stay: anything else only that owner or an officer withdraws (#183).
     */
    public function withdraw(Request $request, int $lot, int $occupancy): RedirectResponse
    {
        $lot = $this->lot($lot);
        $stay = $this->lotStay($lot, $occupancy);
        $owner = $this->owner();
        abort_unless($this->owners->mayWithdraw($owner, $stay), 403);

        $message = 'Give a reason for withdrawing it.';
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => $message]);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => $message]);
        }

        DB::transaction(function () use ($stay, $reason, $lot, $owner) {
            $withdrawn = $this->moves->withdrawStay($stay->id, $reason);
            OwnerChange::record($lot, $owner, 'withdrew', $withdrawn, $stay->contact);
        }, 3);

        return redirect("/register/lots/{$lot->id}")->with('status', "{$stay->contact->name} in {$stay->household->label} is withdrawn.");
    }

    /** The lot, once the person may manage it: a current lot, else 404. */
    private function lot(int $id): Lot
    {
        $lot = Lot::query()->findOrFail($id);
        Gate::authorize('manage-tenancies-on', $lot);
        abort_unless(Lot::current()->whereKey($lot->id)->exists(), 404);

        return $lot;
    }

    /**
     * The lot's current households. Without one there is nowhere to move anyone in (404).
     *
     * @return Collection<int, Household>
     */
    private function households(Lot $lot): Collection
    {
        $households = Household::current()->where('lot_id', $lot->id)->orderBy('id')->get()->sortBy('label', SORT_NATURAL)->values();
        abort_if($households->isEmpty(), 404);

        return $households;
    }

    /** A stay in one of the lot's current households, else 404. */
    private function lotStay(Lot $lot, int $id): Occupancy
    {
        $stay = Occupancy::current()->with(['contact', 'household'])
            ->whereIn('household_id', Household::current()->where('lot_id', $lot->id)->select('id'))
            ->findOrFail($id);
        abort_unless($this->owners->mayActOn($this->owner(), $stay), 404);

        return $stay;
    }

    /** An open stay that has started, so it can end today at the latest. */
    private function leavingStay(Lot $lot, int $id): Occupancy
    {
        $stay = $this->lotStay($lot, $id);
        abort_if($stay->moved_out !== null || $stay->moved_in->toDateString() > $this->moves->today(), 404);

        return $stay;
    }

    private function owner(): Contact
    {
        $user = Auth::user();
        abort_unless($user instanceof Contact, 403);

        return $user;
    }

    /** The email typed, trimmed and in lower case. */
    private function email(Request $request, Lot $lot): string
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']], [
            'email.required' => 'Give their email.',
            'email.email' => 'Give their email.',
        ]);

        return Str::lower(trim($data['email']));
    }

    /**
     * Who the email belongs to: null for nobody, the person when exactly one current person has it, and
     * false when the answer must be no (several contacts, or one that is an organisation, withdrawn,
     * removed or waiting for removal). The owner is never told which.
     */
    private function findByEmail(string $email): Contact|false|null
    {
        $matches = Contact::query()->where('email', $email)->get();
        if ($matches->isEmpty()) {
            return null;
        }
        $person = $matches->first();
        if ($matches->count() > 1 || $person->isOrganisation() || $person->withdrawn_at !== null || $person->removed_at !== null
            || in_array($person->id, Contact::waitingRemovalIds(), true)) {
            return false;
        }

        return $person;
    }

    /**
     * Whether a known person may not be moved in by an owner: they live in another household as a home
     * (moving in would end it), already live in the chosen household, or own this lot today. With no
     * household chosen yet, a person anywhere in the lot's single household counts as already here.
     */
    private function refusal(Contact $person, Lot $lot, ?Household $household): bool
    {
        if ($this->owners->ownershipOf($person, $lot) !== null) {
            return true;
        }
        $open = Occupancy::current()->where('contact_id', $person->id)->whereNull('moved_out')->get();

        return $open->contains(fn (Occupancy $o) => ! $o->isStay() || ($household !== null && $o->household_id === $household->id));
    }

    /** Each look-up counts towards the owner's daily limit, refusals included; past it, nothing is looked up. */
    private function countLookUp(Lot $lot, Contact $owner): void
    {
        $key = 'owner-lookup:'.$owner->id;
        if (RateLimiter::tooManyAttempts($key, SecurityConfig::int('owner_lookups_per_day'))) {
            $this->stop($lot, self::TOO_MANY);
        }
        RateLimiter::hit($key, self::DAY);
    }

    /**
     * A refusal is logged without the person, since the email typed may be anybody's. A refused step 2
     * counts as a look-up too ($count), so posting step 2 directly is no way round the limit.
     */
    private function refuse(Lot $lot, Contact $owner, bool $count = false): never
    {
        if ($count) {
            $this->countLookUp($lot, $owner);
        }
        OwnerChange::record($lot, $owner, 'refused');
        $this->stop($lot, self::REFUSED);
    }

    /**
     * Step 2 again, after a post that could not be saved. It answers whether the email is known, so it
     * counts as a look-up like any other, and showing a known person's name again is logged; posting
     * step 2 directly is no way round the limit. Only a move-in that goes ahead is not counted again.
     *
     * @param  Collection<int, Household>  $households
     * @param  list<string>  $errors
     */
    private function again(Lot $lot, Collection $households, string $email, ?Contact $known, Request $request, array $errors): View
    {
        $owner = $this->owner();
        $this->countLookUp($lot, $owner);
        if ($known !== null) {
            OwnerChange::record($lot, $owner, 'looked_up', null, $known);
        }

        return $this->details($lot, $households, $email, $known, $request->except(['_token', 'email']), $errors);
    }

    /** Back to step 1 with a message, and nothing else. */
    private function stop(Lot $lot, string $message): never
    {
        throw ValidationException::withMessages(['email' => $message])->redirectTo("/my-lots/{$lot->id}/tenants/new");
    }

    /**
     * Step 2. For a known person only the name and address for service, read-only.
     *
     * @param  Collection<int, Household>  $households
     * @param  array<string, mixed>  $input
     * @param  list<string>  $errors
     */
    private function details(Lot $lot, Collection $households, string $email, ?Contact $person, array $input, array $errors = []): View
    {
        $movedIn = (string) ($input['moved_in'] ?? $this->moves->today());
        $settingError = $this->moves->isDate($movedIn) ? $this->moves->settingErrorFor($movedIn) : null;
        $roleHelp = null;
        if ($settingError === null && app(ModuleRegistry::class)->isOn('workhours')) {
            try {
                $day = RoleHelp::dayFor($this->moves->day($movedIn));
                $roleHelp = [];
                foreach (self::OWNER_ROLES as $role) {
                    $roleHelp[$role] = RoleHelp::for($role, $day);
                }
            } catch (MissingPolicySetting $e) {
                $settingError = $e->getMessage();
            }
        }

        return view('register::owner.details', [
            'lot' => $lot,
            'households' => $households,
            'email' => $email,
            'person' => $person === null ? null : ['name' => $person->name, 'address' => $person->address_for_service],
            'input' => $input,
            'formErrors' => $errors,
            'agencies' => app(Agencies::class)->list(),
            'settingError' => $settingError,
            'roleHelp' => $roleHelp,
            'today' => $this->moves->today(),
            'latest' => $this->moves->latestMoveIn(),
        ]);
    }
}
