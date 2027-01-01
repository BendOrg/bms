<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Register\Http\Middleware\LotOwnerControls;
use Modules\Register\Http\Requests\MoveInRules;
use Modules\Register\Http\Requests\MoveOutRules;
use Modules\Register\Http\Requests\StayEndRules;
use Modules\Register\Http\Requests\WithdrawRequest;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\Agencies;
use Modules\Register\Occupancy\Moves;
use Modules\Register\Occupancy\OwnerLookup;
use Modules\Register\Occupancy\OwnerTenancies;
use Modules\Register\Occupancy\StaysToSettle;

/**
 * The routes check the owner's right to the lot (LotOwnerControls). An owner keeps the tenancy records of their own lot: moves a person in (email first) in any role,
 * moves one out, changes their managing agent and withdraws a stay. Every change is logged for the Admin
 * Team. An owner learns as little as possible about people already in BMS: for a known email only the
 * name and address for service, read-only, and nothing at all when the answer is no.
 */
class OwnerTenancyController extends Controller
{
    public const REFUSED = "We can't add this person here. Ask whoever keeps the register.";

    public const TOO_MANY = OwnerLookup::TOO_MANY;

    /** The email the owner's last counted look-up was for, kept in the session until the move-in is saved. */
    private const LOOKED_UP = 'register.owner_looked_up';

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

    public function __construct(private readonly Moves $moves, private readonly OwnerTenancies $owners, private readonly OwnerLookup $lookup, private readonly Agencies $agencies) {}

    /** Step 1: the email of the person moving in. */
    public function create(Lot $lot): View
    {
        $this->households($lot);

        return view('register::owner.email', ['lot' => $lot]);
    }

    /** Step 1 posted: look the email up, counted towards the day's limit, and show step 2. */
    public function lookup(Request $request, Lot $lot): View
    {
        $households = $this->households($lot);
        $email = $this->email($request, $lot);
        $owner = $this->owner();

        $this->countLookUp($lot, $owner);
        $request->session()->put(self::LOOKED_UP, $email);

        $person = $this->lookup->findByEmail($email);
        if ($person === false || ($person !== null && $this->lookup->refused($person, $lot, $households->count() === 1 ? $households->first() : null))) {
            $this->refuse($lot, $owner);
        }
        if ($person !== null) {
            OwnerChange::record($lot, $owner, 'looked_up', null, $person);
        }

        return $this->details($lot, $households, $email, $person, []);
    }

    /** Step 2 posted. The look-up is run again: nothing from step 1 is taken on trust. */
    public function store(Request $request, Lot $lot): View|RedirectResponse
    {
        $households = $this->households($lot);
        $email = $this->email($request, $lot);
        $owner = $this->owner();
        $latest = $this->moves->latestMoveIn();
        // An owner records stays from the day they became owner on: earlier ones are the officers' (#183).
        $since = $this->owners->ownerSince($owner, $lot) ?? abort(403);

        $known = $this->lookup->findByEmail($email);
        if ($known === false) {
            $this->refuse($lot, $owner, true);
        }
        $validator = Validator::make($request->all(), [
            'household_id' => $households->count() === 1 ? ['nullable'] : ['required', 'integer', Rule::in($households->pluck('id')->all())],
            ...MoveInRules::rules(self::OWNER_ROLES, $latest, $since),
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
            'first_name.required' => 'Give a first name.',
            'last_name.required' => 'Give a last name.',
            ...MoveInRules::messages($latest, $since),
        ]);
        $household = $households->count() === 1 ? $households->first()
            : $households->firstWhere('id', (int) ($validator->errors()->has('household_id') ? 0 : $request->input('household_id')));

        // A known person this owner may not move in is refused before anything about them is shown again.
        if ($known !== null && $this->lookup->refused($known, $lot, $household)) {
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

        // A move-in that goes ahead shows a known person's name too: without a look-up counted for this email it
        // counts as one, or step 2 posted directly would try emails without limit (#440).
        if ($request->session()->get(self::LOOKED_UP) !== $email) {
            $this->countLookUp($lot, $owner);
        }

        $moveIn = [
            'role' => $data['role'],
            'moved_in' => $data['moved_in'],
            'expected_until' => $data['expected_until'] ?? null,
            'household_agency' => $data['household_agency'] ?? null,
        ];

        try {
            $occupancy = DB::transaction(function () use ($email, $lot, $owner, $household, $moveIn, $data) {
                // The lot is locked first, so a double click waits here and then finds the contact the first
                // request added: a lock on contacts with the email locks nothing while there are none (#193).
                Lot::query()->lockForUpdate()->findOrFail($lot->id);
                Contact::query()->where('email', $email)->lockForUpdate()->get();
                $person = $this->lookup->findByEmail($email);
                if ($person === false || ($person !== null && $this->lookup->refused($person, $lot, $household))) {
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

        $request->session()->forget(self::LOOKED_UP);

        return redirect()->route('register.lots.show', $lot->id)->with('status', "{$occupancy->contact->name} now lives in {$household->label}, as ".(self::ROLE_PHRASES[$occupancy->role] ?? 'other').'.');
    }

    public function moveOutForm(Lot $lot, int $occupancy): View
    {
        $stay = $this->leavingStay($lot, $occupancy);
        $since = $this->owners->ownerSince($this->owner(), $lot) ?? abort(403);

        return view('register::owner.move-out', ['lot' => $lot, 'occupancy' => $stay, 'today' => $this->moves->today(), 'since' => $since->toDateString()]);
    }

    public function moveOut(Request $request, Lot $lot, int $occupancy): RedirectResponse
    {
        $stay = $this->leavingStay($lot, $occupancy);

        $owner = $this->owner();
        // An owner ends a stay no earlier than the day they became owner (#183).
        $since = $this->owners->ownerSince($owner, $lot) ?? abort(403);
        $data = MoveOutRules::validate($request, $stay, $this->moves->today(), false, $since);

        DB::transaction(function () use ($stay, $data, $lot, $owner) {
            [$fresh] = $this->moves->moveOut($stay->id, $data['moved_out'], $data['notes'] ?? null);
            OwnerChange::record($lot, $owner, 'moved_out', $fresh, $stay->contact);
        }, 3);

        return redirect()->route('register.lots.show', $lot->id)->with('status', "{$stay->contact->name} has moved out.");
    }

    /** A stay on the lot that has not ended gets a new expected end, from today on, logged (#325). */
    public function expectedUntil(Request $request, Lot $lot, int $occupancy): RedirectResponse
    {
        $stay = $this->lotStay($lot, $occupancy);
        abort_unless($stay->moved_out === null && $stay->isStay(), 404);
        $data = StayEndRules::validate($request, $stay, $this->moves->today());

        $owner = $this->owner();
        DB::transaction(function () use ($stay, $data, $lot, $owner) {
            $fresh = $this->moves->changeExpectedEnd($stay->id, $data['expected_until']);
            OwnerChange::record($lot, $owner, 'stay_end', $fresh, $stay->contact, $stay->household);
        }, 3);

        return redirect()->route('register.lots.show', $lot->id)
            ->with('status', 'The stay is now expected to end on '.date('j M Y', strtotime($data['expected_until'])).'.');
    }

    /**
     * The owner confirms a stay someone recorded for themselves on the lot (#452). It settles the same record the
     * officers check, so nobody is asked twice. Nobody confirms their own stay.
     */
    public function confirmStay(Lot $lot, int $occupancy, StaysToSettle $stays): RedirectResponse
    {
        $stay = $this->lotStay($lot, $occupancy);
        $owner = $this->owner();
        abort_if($stay->contact_id === $owner->id, 403, 'Someone else confirms your own stay.');
        $recorded = $stays->awaiting($stay);
        abort_if($recorded === null || $stay->hasMovedOutBy($this->moves->today()), 404);

        $recorded->markChecked($owner);

        return redirect()->route('register.lots.show', $lot->id)->with('status', 'The stay of '.$stay->contact->getAttribute('name').' is confirmed.');
    }

    /**
     * A stay on the lot that began during the owner's ownership and has not ended, without a final account,
     * and not another current owner's own stay: anything else only that owner or an officer withdraws (#183).
     */
    public function withdraw(Request $request, Lot $lot, int $occupancy): RedirectResponse
    {
        $stay = $this->lotStay($lot, $occupancy);
        $owner = $this->owner();
        abort_unless($this->owners->mayWithdraw($owner, $stay), 403);

        // Checked once the stay is found and the owner may withdraw it, so a refusal comes first.
        $reason = WithdrawRequest::reasonFrom($request);

        DB::transaction(function () use ($stay, $reason, $lot, $owner) {
            $withdrawn = $this->moves->withdrawStay($stay->id, $reason);
            OwnerChange::record($lot, $owner, 'withdrew', $withdrawn, $stay->contact);
        }, 3);

        return redirect()->route('register.lots.show', $lot->id)->with('status', "{$stay->contact->name} in {$stay->household->label} is withdrawn.");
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
        return LotOwnerControls::owner();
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

    /** Each look-up counts towards the owner's daily limit, refusals included; past it, nothing is looked up. */
    private function countLookUp(Lot $lot, Contact $owner): void
    {
        if (! $this->lookup->count($owner)) {
            $this->stop($lot, self::TOO_MANY);
        }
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
     * step 2 directly is no way round the limit. Only a move-in that goes ahead after a counted look-up is not counted again.
     *
     * @param  Collection<int, Household>  $households
     * @param  list<string>  $errors
     */
    private function again(Lot $lot, Collection $households, string $email, ?Contact $known, Request $request, array $errors): View
    {
        $owner = $this->owner();
        $this->countLookUp($lot, $owner);
        $request->session()->put(self::LOOKED_UP, $email);
        if ($known !== null) {
            OwnerChange::record($lot, $owner, 'looked_up', null, $known);
        }

        return $this->details($lot, $households, $email, $known, $request->except(['_token', 'email']), $errors);
    }

    /** Back to step 1 with a message, and nothing else. */
    private function stop(Lot $lot, string $message): never
    {
        throw ValidationException::withMessages(['email' => $message])->redirectTo(route('register.my-lots.tenants.create', $lot->id));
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
        // A date not yet valid is read as today, as the help beside the roles is.
        $settingError = $this->moves->settingErrorFor($movedIn);

        // The page asks each household for its agent on the move-in day: their agents are read at once.
        (new EloquentCollection($households->all()))->loadMissing('agents');

        return view('register::owner.details', [
            'lot' => $lot,
            'households' => $households,
            'email' => $email,
            'person' => $person === null ? null : ['name' => $person->name, 'address' => $person->address_for_service],
            'input' => $input,
            'formErrors' => $errors,
            'roles' => Occupancy::roleChoices(self::OWNER_ROLES),
            'agencies' => $this->agencies->list(),
            'settingError' => $settingError,
            // The Bend local day the help beside the roles follows (page slot register.owner-move-in.roles).
            'movedInDay' => $this->moves->day($movedIn),
            'today' => $this->moves->today(),
            'latest' => $this->moves->latestMoveIn(),
        ]);
    }
}
