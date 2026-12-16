<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Register\Http\Requests\MoveOutRules;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\Moves;

/** A resident records the day they moved out of their own home. Every one is logged for the Admin Team. */
class SelfMoveOutController extends Controller
{
    public function __construct(private readonly Moves $moves) {}

    public function form(int $occupancy): View
    {
        $stay = $this->ownHome($occupancy);

        return view('register::me.move-out', ['lot' => $stay->household->lot, 'occupancy' => $stay, 'today' => $this->moves->today()]);
    }

    public function store(Request $request, int $occupancy): RedirectResponse
    {
        $stay = $this->ownHome($occupancy);
        $lot = $stay->household->lot;

        $data = MoveOutRules::validate($request, $stay, $this->moves->today(), own: true);

        $user = $request->user();
        DB::transaction(function () use ($stay, $data, $lot, $user) {
            [$fresh] = $this->moves->moveOut($stay->id, $data['moved_out'], $data['notes'] ?? null);
            OwnerChange::record($lot, $user, 'moved_self_out', $fresh, $user);
        }, 3);

        // A resident who no longer lives on the lot cannot see its page, so they land on their own details.
        $to = Gate::allows('see-lot', $lot) ? route('register.lots.show', $lot->id) : route('register.me');

        return redirect($to)->with('status', "You have moved out of {$stay->household->label}.");
    }

    /** The person's own open home that has started, else 403 or 404. */
    private function ownHome(int $id): Occupancy
    {
        $user = auth()->user();
        abort_unless($user instanceof Contact, 403);

        // Only a live stay is found: not withdrawn, in a household that is not withdrawn, started and not
        // ended. Anything else is 404 for everyone; the gate then only tells someone else's home from your own.
        $stay = Occupancy::current()->with('household.lot', 'contact')
            ->whereHas('household', fn ($q) => $q->current())
            ->whereNull('moved_out')
            ->where('moved_in', '<=', $this->moves->today())
            ->findOrFail($id);
        Gate::authorize('move-out-self', $stay);

        return $stay;
    }
}
