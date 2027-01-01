<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\StaysToSettle;

/** The Admin Team checks what owners did to the tenancies on their lots (#99). */
class OwnerChangeController extends Controller
{
    private const CHECKED_SHOWN = 100;

    public function index(StaysToSettle $stays): View
    {
        $with = ['lot', 'owner', 'person', 'household', 'occupancy', 'checker'];

        $unchecked = OwnerChange::query()->unchecked()->with($with)->orderBy('id')->get();

        return view('register::owner-changes.index', [
            'unchecked' => $unchecked,
            // Nobody checks their own work (#195): another officer checks these.
            'selfRecorded' => $unchecked->filter(fn (OwnerChange $c) => (int) $c->owner_contact_id === (int) auth()->id())->pluck('id')->all(),
            // The stays whose owner was asked to confirm them: an officer may still do it (#452).
            'ownerAsked' => $unchecked->filter(fn (OwnerChange $c) => $c->confirmsStay() && $c->occupancy !== null
                && $c->occupancy->getAttribute('withdrawn_at') === null && $stays->ownersFor($c->occupancy)->isNotEmpty())->pluck('id')->all(),
            'pastEnd' => $stays->pastEndForOfficers(),
            'checked' => OwnerChange::query()->whereNotNull('checked_at')->with($with)
                ->orderByDesc('checked_at')->orderByDesc('id')->limit(self::CHECKED_SHOWN)->get(),
        ]);
    }

    public function checked(int $change): RedirectResponse
    {
        $change = OwnerChange::query()->findOrFail($change);
        // Nobody checks their own work: an officer who owns a lot made this change themselves (#195).
        abort_if((int) $change->owner_contact_id === (int) auth()->id(), 403, 'Another officer checks a change you made.');
        $change->markChecked(auth()->user());

        return redirect()->route('register.owner-changes.index')->with('status', 'Marked as checked.');
    }
}
