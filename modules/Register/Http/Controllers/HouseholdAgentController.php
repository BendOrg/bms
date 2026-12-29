<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Register\Http\Middleware\LotOwnerControls;
use Modules\Register\Http\Requests\WithdrawRequest;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\Agencies;
use Modules\Register\Occupancy\Moves;
use Modules\Register\Occupancy\OwnerLookup;
use Modules\Register\Occupancy\OwnerTenancies;

/**
 * A household's managing agent, recorded from a date. Officers record it on any household; an owner
 * records it on the households of their own lot, and the Admin Team sees what they changed.
 */
class HouseholdAgentController extends Controller
{
    public function __construct(private readonly Moves $moves, private readonly Agencies $agencies, private readonly OwnerTenancies $tenancies, private readonly OwnerLookup $lookup) {}

    public function store(Request $request, int $household): RedirectResponse
    {
        $household = Household::current()->findOrFail($household);

        return $this->save($request, $household);
    }

    /** The route has checked the owner's right to the lot (LotOwnerControls). */
    public function storeForOwner(Request $request, Lot $lot, int $household): RedirectResponse
    {
        $household = Household::current()->where('lot_id', $lot->id)->findOrFail($household);

        return $this->save($request, $household, $lot, LotOwnerControls::owner());
    }

    /** A wrong record is withdrawn with a reason, never edited or deleted. */
    public function withdraw(WithdrawRequest $request, int $agent): RedirectResponse
    {
        $reason = $request->reason();

        $withdrawn = DB::transaction(function () use ($agent, $reason) {
            $fresh = HouseholdAgent::current()->with('household')->lockForUpdate()->findOrFail($agent);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect()->to(route('register.lots.show', $withdrawn->household->lot_id)."#household-{$withdrawn->household_id}")
            ->with('status', 'The managing agent record is withdrawn.');
    }

    /** The route has checked the owner's right to the lot (LotOwnerControls). */
    public function withdrawForOwner(WithdrawRequest $request, Lot $lot, int $agent): RedirectResponse
    {
        $owner = LotOwnerControls::owner();
        $reason = $request->reason();

        $withdrawn = DB::transaction(function () use ($agent, $reason, $lot, $owner) {
            $fresh = HouseholdAgent::current()->with('household')
                ->whereIn('household_id', Household::current()->where('lot_id', $lot->id)->select('id'))
                ->lockForUpdate()->findOrFail($agent);
            // Only a record that began during the owner's ownership; earlier history is the officers' (#183).
            $tenancies = $this->tenancies;
            abort_unless($tenancies->beganDuring($fresh->applies_from->toDateString(), $tenancies->ownershipsOn($owner, $lot)), 403);
            $fresh->withdraw($reason);
            OwnerChange::record($lot, $owner, 'withdrew', null, null, $fresh->household);

            return $fresh;
        }, 3);

        return redirect()->to(route('register.lots.show', $lot->id)."#household-{$withdrawn->household_id}")
            ->with('status', 'The managing agent record is withdrawn.');
    }

    private function save(Request $request, Household $household, ?Lot $ownersLot = null, ?Contact $owner = null): RedirectResponse
    {
        $latest = $this->moves->latestMoveIn();
        // An owner records an agent from the day they became owner on: earlier ones are the officers' (#183).
        $since = $owner === null ? null : ($this->tenancies->ownerSince($owner, $ownersLot) ?? abort(403));
        if ($owner !== null && $this->agencies->isNew($request->only('agency'))) {
            $this->lookup->countAgencyEmail($owner, $request->input('agency_email'));
        }
        $data = $request->validate([
            ...$this->agencies->rules(),
            'applies_from' => ['required', 'date_format:Y-m-d', ...($since === null ? [] : ["after_or_equal:{$since->toDateString()}"]), "before_or_equal:{$latest}"],
        ], [
            ...$this->agencies->messages(),
            'applies_from.required' => 'Give the date it applies from, as year-month-day.',
            'applies_from.date_format' => 'Give the date it applies from, as year-month-day.',
            'applies_from.before_or_equal' => 'The date can be at most a year from today ('.$latest.').',
            ...($since === null ? [] : [
                'applies_from.after_or_equal' => 'The date cannot be before you became owner of this lot ('.$since->format('j M Y').'). Ask whoever keeps the register to record an earlier one.',
            ]),
        ]);

        $record = DB::transaction(function () use ($household, $data, $ownersLot, $owner) {
            $agency = $this->agencies->resolve($data);
            $record = $this->moves->recordHouseholdAgent($household, $agency, $data['applies_from']);
            if ($ownersLot !== null) {
                if ($this->agencies->isNew($data)) {
                    OwnerChange::record($ownersLot, $owner, 'added_agency', null, $agency);
                }
                OwnerChange::record($ownersLot, $owner, 'managing_agent', null, $agency, $household);
            }

            return $record;
        }, 3);

        return redirect()->to(route('register.lots.show', $household->lot_id)."#household-{$household->id}")
            ->with('status', $record->agent_contact_id === null ? 'The managing agent is recorded as none.' : 'The managing agent is saved.');
    }
}
