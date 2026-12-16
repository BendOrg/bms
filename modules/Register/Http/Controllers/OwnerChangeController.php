<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Register\Models\OwnerChange;

/** The Admin Team checks what owners did to the tenancies on their lots (#99). */
class OwnerChangeController extends Controller
{
    private const CHECKED_SHOWN = 100;

    public function index(): View
    {
        Gate::authorize('edit-register');
        $with = ['lot', 'owner', 'person', 'household', 'occupancy', 'checker'];

        return view('register::owner-changes.index', [
            'unchecked' => OwnerChange::query()->unchecked()->with($with)->orderBy('id')->get(),
            'checked' => OwnerChange::query()->whereNotNull('checked_at')->with($with)
                ->orderByDesc('checked_at')->orderByDesc('id')->limit(self::CHECKED_SHOWN)->get(),
        ]);
    }

    public function checked(int $change): RedirectResponse
    {
        Gate::authorize('edit-register');
        $change = OwnerChange::query()->findOrFail($change);
        // Nobody checks their own work: an officer who owns a lot made this change themselves (#195).
        abort_if((int) $change->owner_contact_id === (int) auth()->id(), 403, 'Another officer checks a change you made.');
        $change->markChecked(auth()->user());

        return redirect('/owner-changes')->with('status', 'Marked as checked.');
    }
}
