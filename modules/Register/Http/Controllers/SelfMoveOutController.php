<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Register\Moves;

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
        $today = $this->moves->today();
        $movedIn = $stay->moved_in->toDateString();

        $data = $request->validate([
            'moved_out' => ['required', 'date_format:Y-m-d', "after_or_equal:{$movedIn}", "before_or_equal:{$today}"],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'moved_out.required' => 'Give the moving-out date as year-month-day.',
            'moved_out.date_format' => 'Give the moving-out date as year-month-day.',
            'moved_out.after_or_equal' => 'The moving-out date is before the day you moved in ('.$movedIn.').',
            'moved_out.before_or_equal' => 'The moving-out date cannot be after today ('.$today.').',
        ]);

        $user = $request->user();
        DB::transaction(function () use ($stay, $data, $lot, $user) {
            [$fresh] = $this->moves->moveOut($stay->id, $data['moved_out'], $data['notes'] ?? null);
            OwnerChange::record($lot, $user, 'moved_self_out', $fresh, $user);
        }, 3);

        // A resident who no longer lives on the lot cannot see its page, so they land on their own details.
        $to = Gate::allows('see-lot', $lot) ? "/register/lots/{$lot->id}" : '/me';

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
