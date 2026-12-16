<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Register\Models\CurrencyChoice;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Register\Agencies;
use Modules\Register\Register\Moves;

class OwnershipController extends Controller
{
    public function __construct(private readonly Agencies $agencies) {}

    public function create(int $lot)
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);

        return view('register::ownership.create', [
            'lot' => $lot,
            'owners' => LotOwner::currentOwnersOf($lot->id)->with('contact')->get(),
            'latest' => app(Moves::class)->latestMoveIn(),
            'contacts' => Contact::offerable()->orderByRaw('coalesce(organisation_name, last_name)')->orderBy('last_name')->orderBy('first_name')->get(),
            'agencies' => $this->agencies->list(),
            'today' => now()->timezone('Australia/Sydney')->toDateString(),
        ]);
    }

    /**
     * A new owner from a date; the current ownership ends that day, as a move-out does. The owner
     * is an existing contact, or a new organisation contact (with no log-in) for the person we write to.
     */
    public function store(Request $request, int $lot): RedirectResponse
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);
        // Typed ahead for a settlement, but at most as far ahead as a move-in: further is a typo in the year (#182).
        $latest = app(Moves::class)->latestMoveIn();

        $data = $request->validate([
            'mode' => ['required', Rule::in(['replace', 'add'])],
            'owner_kind' => ['required', Rule::in(['existing', 'new_organisation'])],
            'contact_id' => ['required_if:owner_kind,existing', 'nullable', Rule::exists('contacts', 'id')->whereNull('withdrawn_at')->whereNull('removed_at')->whereNotIn('id', Contact::waitingRemovalIds())],
            'organisation_name' => ['required_if:owner_kind,new_organisation', 'nullable', 'string', 'max:120'],
            'first_name' => ['required_if:owner_kind,new_organisation', 'nullable', 'string', 'max:100'],
            'last_name' => ['required_if:owner_kind,new_organisation', 'nullable', 'string', 'max:100'],
            // An organisation has no log-in, so it may share the email of its person's own contact.
            'email' => ['nullable', 'email', 'max:255'],
            'owned_from' => ['required', 'date_format:Y-m-d', "before_or_equal:{$latest}"],
            ...$this->agencies->rules(),
        ], [
            ...$this->agencies->messages(),
            'mode.required' => 'Say whether the new owner replaces the current owners or is also an owner.',
            'owner_kind.required' => 'Say whether the new owner is someone on record or a new organisation.',
            'contact_id.required_if' => 'Choose the new owner.',
            'organisation_name.required_if' => 'Give the name of the new organisation.',
            'first_name.required_if' => 'Give the first name of the person we write to at the organisation.',
            'last_name.required_if' => 'Give the last name of the person we write to at the organisation.',
            'email.email' => 'Give a valid email for the organisation, or leave it empty.',
            'owned_from.required' => 'Give the date they became owner as year-month-day.',
            'owned_from.date_format' => 'Give the date they became owner as year-month-day.',
            'owned_from.before_or_equal' => 'The new owner can be entered at most a year ahead, to '.date('j M Y', strtotime($latest)).'. Check the year.',
        ]);

        DB::transaction(function () use ($data, $lot) {
            $open = LotOwner::current()->where('lot_id', $lot->id)
                ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $data['owned_from']))
                ->lockForUpdate()->get();

            // Already an owner on that day: not added twice.
            $already = $data['owner_kind'] === 'existing'
                ? $open->first(fn (LotOwner $o) => (int) $o->contact_id === (int) $data['contact_id'])
                : null;
            if ($already !== null) {
                throw ValidationException::withMessages(['owner_kind' => 'They are already an owner of this lot.']);
            }

            if ($data['mode'] === 'replace') {
                $latestStart = $open->max(fn (LotOwner $o) => $o->owned_from->toDateString());
                if ($latestStart !== null && $data['owned_from'] < $latestStart) {
                    throw ValidationException::withMessages(['owned_from' => 'The new owner cannot start before the current ownership began ('.date('j M Y', strtotime($latestStart)).').']);
                }
                // Whoever owns now stops owning on the new start date.
                foreach ($open as $owner) {
                    $owner->owned_to = $data['owned_from'];
                    $owner->save();
                }
            }

            $new = new LotOwner;
            $new->lot_id = $lot->id;
            $new->owned_from = $data['owned_from'];
            $new->agent_contact_id = $this->agencies->resolve($data)?->id;

            if ($data['owner_kind'] === 'existing') {
                $new->contact_id = $data['contact_id'];
            } else {
                $organisation = new Contact;
                $organisation->organisation_name = trim($data['organisation_name']);
                $organisation->first_name = trim($data['first_name']);
                $organisation->last_name = trim($data['last_name']);
                $organisation->email = ($data['email'] ?? null) ? Str::lower(trim($data['email'])) : null;
                // An organisation contact never has a log-in.
                $organisation->login = LoginKind::None;
                $organisation->save();
                $new->contact_id = $organisation->id;
            }
            $new->save();
        }, 3);

        return redirect("/register/lots/{$lot->id}")->with('status', $data['mode'] === 'replace'
            ? 'The new owner is recorded. The earlier ownership ended on the same day.'
            : 'The co-owner is recorded.');
    }

    /**
     * The currency this owner pays their work-hour bill in, from a date (#72 follow-up). Dated like a signed
     * policy: a later choice takes over from its date, and a mistake is withdrawn rather than edited.
     */
    public function currency(Request $request, int $owner): RedirectResponse
    {
        Gate::authorize('edit-register');
        $owner = LotOwner::current()->with('contact')->findOrFail($owner);
        // Only the owner who pays the invoices chooses how they pay the work-hour bill.
        if (! $owner->receives_invoice || ! $owner->hasNotEndedBy(LotOwner::today())) {
            throw ValidationException::withMessages(['currency' => 'Only the owner who receives the invoices chooses the work hours currency.']);
        }
        $from = $owner->owned_from->toDateString();

        $data = $request->validate([
            'currency' => ['required', Rule::in(CurrencyChoice::CURRENCIES)],
            'effective_from' => ['required', 'date_format:Y-m-d', "after_or_equal:{$from}",
                Rule::unique('currency_choices', 'effective_from')->where('lot_owner_id', $owner->id)->whereNull('withdrawn_at')],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'currency.required' => 'Choose the currency.',
            'currency.in' => 'Choose the currency.',
            'effective_from.required' => 'Give the date the choice starts as year-month-day.',
            'effective_from.date_format' => 'Give the date the choice starts as year-month-day.',
            'effective_from.after_or_equal' => 'The choice cannot start before the ownership began ('.$owner->owned_from->format('j M Y').').',
            'effective_from.unique' => 'This owner already has a choice starting that day; withdraw it first.',
        ]);

        $choice = new CurrencyChoice;
        $choice->lot_owner_id = $owner->id;
        $choice->currency = $data['currency'];
        $choice->effective_from = $data['effective_from'];
        $notes = trim((string) ($data['notes'] ?? ''));
        $choice->notes = $notes === '' ? null : $notes;
        $choice->save();

        $name = CurrencyChoice::label($choice->currency, $this->alternativeName());

        return redirect("/register/lots/{$owner->lot_id}")
            ->with('status', "{$owner->contact->name} pays work hours in {$name} from {$choice->effective_from->format('j M Y')}.");
    }

    /** The alternative currency's name today, or null when the policy setting is missing. */
    private function alternativeName(): ?string
    {
        try {
            return trim(setting('wh.alt_currency_name', now()->timezone('Australia/Sydney'))) ?: null;
        } catch (MissingPolicySetting) {
            return null;
        }
    }

    /** The agency that receives notices for this owner: changed later by whoever edits the register, audited. */
    public function agent(Request $request, int $owner): RedirectResponse
    {
        Gate::authorize('edit-register');
        $data = $request->validate($this->agencies->rules(), $this->agencies->messages());

        $owner = DB::transaction(function () use ($owner, $data) {
            $owner = LotOwner::current()->lockForUpdate()->findOrFail($owner);
            abort_if($this->hasEnded($owner), 404);
            $owner->agent_contact_id = $this->agencies->resolve($data)?->id;
            $owner->save();

            return $owner;
        }, 3);

        return redirect("/register/lots/{$owner->lot_id}")->with('status', $owner->agent_contact_id === null ? 'The agent is cleared.' : 'The agent is saved.');
    }

    /** An owner sets the agent of an ownership on their own lot; the Admin Team sees what they changed. */
    public function agentForOwner(Request $request, int $lot, int $owner): RedirectResponse
    {
        $lot = Lot::query()->findOrFail($lot);
        Gate::authorize('manage-tenancies-on', $lot);
        abort_unless(Lot::current()->whereKey($lot->id)->exists(), 404);
        $actor = Auth::user();
        abort_unless($actor instanceof Contact, 403);
        // Only the owner's own ownership: a co-owner's agent, or a buyer's entered ahead, is theirs or an officer's (#184).
        $ownership = LotOwner::current()->where('lot_id', $lot->id)->where('contact_id', $actor->id)->findOrFail($owner);
        abort_if($this->hasEnded($ownership), 404);

        $data = $request->validate($this->agencies->rules(), $this->agencies->messages());

        DB::transaction(function () use ($ownership, $data, $lot, $actor) {
            $fresh = LotOwner::current()->where('contact_id', $actor->id)->lockForUpdate()->findOrFail($ownership->id);
            $agency = $this->agencies->resolve($data);
            if ($this->agencies->isNew($data)) {
                OwnerChange::record($lot, $actor, 'added_agency', null, $agency);
            }
            $fresh->agent_contact_id = $agency?->id;
            $fresh->save();
            OwnerChange::record($lot, $actor, 'owner_agent', null, $agency);
        }, 3);

        return redirect("/register/lots/{$lot->id}")->with('status', 'The agent is saved.');
    }

    /** An ownership that ended today or before. */
    private function hasEnded(LotOwner $owner): bool
    {
        return ! $owner->hasNotEndedBy(LotOwner::today());
    }

    /** One ownership ends on a date; the other owners stay. */
    public function end(Request $request, int $owner): RedirectResponse
    {
        Gate::authorize('edit-register');
        // An owner of today, a seller whose settlement is entered ahead included (#182).
        $owner = LotOwner::currentOwnersOf(LotOwner::query()->findOrFail($owner)->lot_id)->findOrFail($owner);
        $from = $owner->owned_from->toDateString();
        $today = now()->timezone('Australia/Sydney')->toDateString();

        $data = $request->validate([
            'owned_to' => ['required', 'date_format:Y-m-d', "after_or_equal:{$from}", "before_or_equal:{$today}"],
        ], [
            'owned_to.required' => 'Give the date the ownership ended as year-month-day.',
            'owned_to.date_format' => 'Give the date the ownership ended as year-month-day.',
            'owned_to.after_or_equal' => 'The ownership cannot end before it began ('.$owner->owned_from->format('j M Y').').',
            'owned_to.before_or_equal' => 'The ownership cannot end after today ('.$today.').',
        ]);

        $owner->owned_to = $data['owned_to'];
        $owner->save();

        return redirect("/register/lots/{$owner->lot_id}")->with('status', 'The ownership is ended.');
    }

    /** Invoices for the lot go to this owner. The tick only moves to a current owner of the lot, so it is never left off. */
    public function receivesInvoice(int $lot, int $owner): RedirectResponse
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);

        $chosen = DB::transaction(function () use ($lot, $owner) {
            $chosen = LotOwner::currentOwnersOf($lot->id)->with('contact')->lockForUpdate()->findOrFail($owner);
            // Someone being removed receives no more invoices (#76).
            abort_if($chosen->contact->isRemovalWaiting(), 422, Contact::REMOVAL_WAITING);
            LotOwner::moveInvoiceTickTo($chosen);

            return $chosen;
        }, 3);

        return redirect("/register/lots/{$lot->id}")->with('status', "Invoices for this lot now go to {$chosen->contact->name}.");
    }
}
