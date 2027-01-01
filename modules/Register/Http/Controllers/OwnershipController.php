<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\Events\OwnershipChanged;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Http\Middleware\LotOwnerControls;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\Agencies;
use Modules\Register\Occupancy\Moves;
use Modules\Register\Occupancy\OwnerLookup;
use Modules\Register\Occupancy\Ownerships;

/** A lot's owners: adding and ending an ownership, the owner who receives the invoices, and the owner's agency. */
class OwnershipController extends Controller
{
    public function __construct(private readonly Agencies $agencies, private readonly Moves $moves, private readonly Ownerships $ownerships) {}

    public function create(int $lot): View
    {
        $lot = Lot::current()->findOrFail($lot);

        return view('register::ownership.create', [
            'lot' => $lot,
            'owners' => LotOwner::currentOwnersOf($lot->id)->with('contact')->get(),
            'latest' => $this->moves->latestMoveIn(),
            'contacts' => Contact::offerable()->orderByRaw('coalesce(organisation_name, last_name)')->orderBy('last_name')->orderBy('first_name')->get(),
            'agencies' => $this->agencies->list(),
            'today' => BendDate::todayString(),
        ]);
    }

    /**
     * A new owner from a date; the current ownership ends that day, as a move-out does. The owner
     * is an existing contact, or a new organisation contact (with no log-in) for the person we write to.
     */
    public function store(Request $request, int $lot): RedirectResponse
    {
        $lot = Lot::current()->findOrFail($lot);
        // Typed ahead for a settlement, but at most as far ahead as a move-in: further is a typo in the year (#182).
        $latest = $this->moves->latestMoveIn();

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

        $this->ownerships->record($lot, $data);

        return redirect()->route('register.lots.show', $lot->id)->with('status', $data['mode'] === 'replace'
            ? 'The new owner is recorded. The earlier ownership ended on the same day.'
            : 'The co-owner is recorded.');
    }

    /** The agency that receives notices for this owner: changed later by whoever edits the register, audited. */
    public function agent(Request $request, int $owner): RedirectResponse
    {
        $data = $request->validate($this->agencies->rules(), $this->agencies->messages());

        $owner = DB::transaction(function () use ($owner, $data) {
            $owner = LotOwner::current()->lockForUpdate()->findOrFail($owner);
            abort_if($this->hasEnded($owner), 404);
            $owner->agent_contact_id = $this->agencies->resolve($data)?->id;
            $owner->save();

            return $owner;
        }, 3);

        return redirect()->route('register.lots.show', $owner->lot_id)->with('status', $owner->agent_contact_id === null ? 'The agent is cleared.' : 'The agent is saved.');
    }

    /** An owner sets the agent of an ownership on their own lot; the Admin Team sees what they changed. */
    public function agentForOwner(Request $request, OwnerLookup $lookup, Lot $lot, int $owner): RedirectResponse
    {
        $actor = LotOwnerControls::owner();
        // Only the owner's own ownership: a co-owner's agent, or a buyer's entered ahead, is theirs or an officer's (#184).
        $ownership = LotOwner::current()->where('lot_id', $lot->id)->where('contact_id', $actor->id)->findOrFail($owner);
        abort_if($this->hasEnded($ownership), 404);

        if ($this->agencies->isNew($request->only('agency'))) {
            $lookup->countAgencyEmail($actor, $request->input('agency_email'));
        }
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

        return redirect()->route('register.lots.show', $lot->id)->with('status', 'The agent is saved.');
    }

    /** An ownership that ended today or before. */
    private function hasEnded(LotOwner $owner): bool
    {
        return ! $owner->hasNotEndedBy(LotOwner::today());
    }

    /** One ownership ends on a date; the other owners stay. */
    public function end(Request $request, int $owner): RedirectResponse
    {
        // An owner of today, a seller whose settlement is entered ahead included (#182).
        $owner = LotOwner::currentOwnersOf(LotOwner::query()->findOrFail($owner)->lot_id)->findOrFail($owner);
        $from = $owner->owned_from->toDateString();
        $today = BendDate::todayString();

        $data = $request->validate([
            'owned_to' => ['required', 'date_format:Y-m-d', "after_or_equal:{$from}", "before_or_equal:{$today}"],
        ], [
            'owned_to.required' => 'Give the date the ownership ended as year-month-day.',
            'owned_to.date_format' => 'Give the date the ownership ended as year-month-day.',
            'owned_to.after_or_equal' => 'The ownership cannot end before it began ('.Format::date($owner->owned_from).').',
            'owned_to.before_or_equal' => 'The ownership cannot end after today ('.$today.').',
        ]);

        $owner->owned_to = $data['owned_to'];
        $owner->save();
        OwnershipChanged::dispatch(RegisterReader::ownershipOf($owner));

        return redirect()->route('register.lots.show', $owner->lot_id)->with('status', 'The ownership is ended.');
    }

    /** Invoices for the lot go to this owner. The tick only moves to a current owner of the lot, so it is never left off. */
    public function receivesInvoice(int $lot, int $owner): RedirectResponse
    {
        $lot = Lot::current()->findOrFail($lot);

        $chosen = DB::transaction(fn () => $this->sendInvoicesTo($lot, $owner), 3);

        return redirect()->route('register.lots.show', $lot->id)->with('status', "Invoices for this lot now go to {$chosen->contact->getAttribute('name')}.");
    }

    /** An owner of the lot chooses which of its owners pays the bills, or confirms the one BMS ticked; no approval (#475). */
    public function receivesInvoiceForOwner(Lot $lot, int $owner): RedirectResponse
    {
        $actor = LotOwnerControls::owner();
        $chosen = DB::transaction(function () use ($lot, $owner, $actor) {
            $chosen = $this->sendInvoicesTo($lot, $owner);
            if ($chosen->wasChanged(['receives_invoice', 'invoice_chosen_at'])) {
                OwnerChange::record($lot, $actor, 'invoice_payer', null, $chosen->contact);
            }

            return $chosen;
        }, 3);

        return redirect(route('register.lots.show', $lot->id, false).'#owner-'.$chosen->id)->with('status', "Lot {$lot->lot_no}: the bills go to {$chosen->contact->getAttribute('name')}.");
    }

    /** Inside the caller's transaction. */
    private function sendInvoicesTo(Lot $lot, int $owner): LotOwner
    {
        $chosen = LotOwner::currentOwnersOf($lot->id)->with('contact')->lockForUpdate()->findOrFail($owner);
        // Someone being removed receives no more invoices (#76).
        abort_if($chosen->contact->isRemovalWaiting(), 422, Contact::REMOVAL_WAITING);
        LotOwner::moveInvoiceTickTo($chosen, chosen: true);

        return $chosen;
    }
}
