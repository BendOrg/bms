<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;

class RollController extends Controller
{
    /** The NA Roll: each lot with its owners and tenants as they stand today, and where to write to each. */
    public function index()
    {
        Gate::authorize('view-roll');
        $today = now()->timezone('Australia/Sydney')->toDateString();

        $lots = Lot::current()->get()->sortBy('lot_no', SORT_NATURAL)->values();

        $owners = LotOwner::current()
            ->whereIn('lot_id', $lots->pluck('id'))
            ->where('owned_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $today))
            ->with(['contact', 'agency'])->orderBy('owned_from')->orderBy('id')->get()
            ->groupBy('lot_id');

        $tenants = Occupancy::current()
            ->where('role', 'tenant')
            ->where('moved_in', '<=', $today)
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today))
            ->whereHas('household', fn ($q) => $q->current()->whereIn('lot_id', $lots->pluck('id')))
            ->with(['contact', 'household.agents.agency'])->orderBy('moved_in')->orderBy('id')->get()
            ->groupBy(fn (Occupancy $o) => $o->household->lot_id);

        return view('register::roll.index', [
            'lots' => $lots,
            'owners' => $owners,
            'tenants' => $tenants,
            'today' => $today,
            'bendHomes' => Occupancy::bendHomesOf(
                $owners->flatten()->pluck('contact_id')->merge($tenants->flatten()->pluck('contact_id'))->unique()
            ),
            'printedOn' => now()->timezone('Australia/Sydney')->format('j M Y'),
        ]);
    }
}
