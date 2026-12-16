<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Register\Agencies;
use Modules\Register\Register\Moves;
use Modules\Register\Register\OwnerTenancies;

/**
 * A household's managing agent, recorded from a date. Officers record it on any household; an owner
 * records it on the households of their own lot, and the Admin Team sees what they changed.
 */
class HouseholdAgentController extends Controller
{
    public function __construct(private readonly Moves $moves, private readonly Agencies $agencies) {}

    public function store(Request $request, int $household): RedirectResponse
    {
        Gate::authorize('edit-register');
        $household = Household::current()->findOrFail($household);

        return $this->save($request, $household);
    }

    public function storeForOwner(Request $request, int $lot, int $household): RedirectResponse
    {
        $lot = Lot::query()->findOrFail($lot);
        Gate::authorize('manage-tenancies-on', $lot);
        abort_unless(Lot::current()->whereKey($lot->id)->exists(), 404);
        $household = Household::current()->where('lot_id', $lot->id)->findOrFail($household);

        $owner = Auth::user();
        abort_unless($owner instanceof Contact, 403);

        return $this->save($request, $household, $lot, $owner);
    }

    /** A wrong record is withdrawn with a reason, never edited or deleted. */
    public function withdraw(Request $request, int $agent): RedirectResponse
    {
        Gate::authorize('edit-register');
        $reason = $this->reason($request);

        $withdrawn = DB::transaction(function () use ($agent, $reason) {
            $fresh = HouseholdAgent::current()->with('household')->lockForUpdate()->findOrFail($agent);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect("/register/lots/{$withdrawn->household->lot_id}#household-{$withdrawn->household_id}")
            ->with('status', 'The managing agent record is withdrawn.');
    }

    public function withdrawForOwner(Request $request, int $lot, int $agent): RedirectResponse
    {
        $lot = Lot::query()->findOrFail($lot);
        Gate::authorize('manage-tenancies-on', $lot);
        abort_unless(Lot::current()->whereKey($lot->id)->exists(), 404);
        $owner = Auth::user();
        abort_unless($owner instanceof Contact, 403);
        $reason = $this->reason($request);

        $withdrawn = DB::transaction(function () use ($agent, $reason, $lot, $owner) {
            $fresh = HouseholdAgent::current()->with('household')
                ->whereIn('household_id', Household::current()->where('lot_id', $lot->id)->select('id'))
                ->lockForUpdate()->findOrFail($agent);
            // Only a record that began during the owner's ownership; earlier history is the officers' (#183).
            $tenancies = app(OwnerTenancies::class);
            abort_unless($tenancies->beganDuring($fresh->applies_from->toDateString(), $tenancies->ownershipsOn($owner, $lot)), 403);
            $fresh->withdraw($reason);
            OwnerChange::record($lot, $owner, 'withdrew', null, null, $fresh->household);

            return $fresh;
        }, 3);

        return redirect("/register/lots/{$lot->id}#household-{$withdrawn->household_id}")
            ->with('status', 'The managing agent record is withdrawn.');
    }

    private function reason(Request $request): string
    {
        $message = 'Give a reason for withdrawing it.';
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => $message]);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => $message]);
        }

        return $reason;
    }

    private function save(Request $request, Household $household, ?Lot $ownersLot = null, ?Contact $owner = null): RedirectResponse
    {
        $latest = $this->moves->latestMoveIn();
        $data = $request->validate([
            ...$this->agencies->rules(),
            'applies_from' => ['required', 'date_format:Y-m-d', "before_or_equal:{$latest}"],
        ], [
            ...$this->agencies->messages(),
            'applies_from.required' => 'Give the date it applies from, as year-month-day.',
            'applies_from.date_format' => 'Give the date it applies from, as year-month-day.',
            'applies_from.before_or_equal' => 'The date can be at most a year from today ('.$latest.').',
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

        return redirect("/register/lots/{$household->lot_id}#household-{$household->id}")
            ->with('status', $record->agent_contact_id === null ? 'The managing agent is recorded as none.' : 'The managing agent is saved.');
    }
}
