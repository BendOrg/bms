<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Register\Moves;

/**
 * A household's managing agent, recorded from a date. Officers record it on any household; an owner
 * records it on the households of their own lot, and the Admin Team sees what they changed.
 */
class HouseholdAgentController extends Controller
{
    public function __construct(private readonly Moves $moves) {}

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

    private function save(Request $request, Household $household, ?Lot $ownersLot = null, ?Contact $owner = null): RedirectResponse
    {
        $latest = $this->moves->latestMoveIn();
        $data = $request->validate([
            'agent' => ['nullable', 'string', 'max:500'],
            'applies_from' => ['required', 'date_format:Y-m-d', "before_or_equal:{$latest}"],
        ], [
            'agent.max' => 'The managing agent can be at most 500 characters.',
            'applies_from.required' => 'Give the date it applies from, as year-month-day.',
            'applies_from.date_format' => 'Give the date it applies from, as year-month-day.',
            'applies_from.before_or_equal' => 'The date can be at most a year from today ('.$latest.').',
        ]);

        $record = DB::transaction(function () use ($household, $data, $ownersLot, $owner) {
            $record = $this->moves->recordHouseholdAgent($household, $data['agent'] ?? null, $data['applies_from']);
            if ($ownersLot !== null) {
                OwnerChange::record($ownersLot, $owner, 'managing_agent', null, null, $household);
            }

            return $record;
        }, 3);

        return redirect("/register/lots/{$household->lot_id}#household-{$household->id}")
            ->with('status', $record->agent === null ? 'The managing agent is recorded as none.' : 'The managing agent is saved.');
    }
}
