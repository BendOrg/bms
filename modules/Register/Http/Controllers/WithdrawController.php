<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Modules\Register\Http\Requests\WithdrawRequest;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Occupancy\Moves;
use Modules\Register\Occupancy\Withdrawals;

/**
 * Wrong entries are withdrawn with a reason (ruling 1), never deleted. An occupancy, an ownership or an
 * Electricity Agreement that ended is ended with a date instead; withdrawing is for entries that should
 * never have been made.
 */
class WithdrawController extends Controller
{
    public function __construct(private readonly Moves $moves, private readonly Withdrawals $withdrawals) {}

    /** The occupancy, and its final account if one is still open, go together. */
    public function occupancy(WithdrawRequest $request, int $occupancy): RedirectResponse
    {
        $reason = $request->reason();

        $withdrawn = $this->moves->withdrawStay($occupancy, $reason);

        return redirect()->route('register.lots.show', $withdrawn->household->lot_id)
            ->with('status', "{$withdrawn->contact->name} in {$withdrawn->household->label} is withdrawn.");
    }

    public function owner(WithdrawRequest $request, int $owner): RedirectResponse
    {
        $reason = $request->reason();

        $withdrawn = DB::transaction(function () use ($owner, $reason) {
            $fresh = LotOwner::current()->lockForUpdate()->findOrFail($owner);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect()->route('register.lots.show', $withdrawn->lot_id)->with('status', 'The ownership is withdrawn.');
    }

    public function signature(WithdrawRequest $request, int $signature): RedirectResponse
    {
        $reason = $request->reason();

        $withdrawn = DB::transaction(function () use ($signature, $reason) {
            $fresh = PolicySignature::current()->with(['household', 'version.policy'])->lockForUpdate()->findOrFail($signature);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        $title = $withdrawn->version->policy->title;

        return redirect($withdrawn->household ? route('register.lots.show', $withdrawn->household->lot_id) : route('register.overview'))
            ->with('status', "The signature of the {$title} is withdrawn.");
    }

    public function infoPack(WithdrawRequest $request, int $row): RedirectResponse
    {
        $reason = $request->reason();

        $withdrawn = DB::transaction(function () use ($row, $reason) {
            $fresh = ElectricityAgreement::current()->with('household')->lockForUpdate()->findOrFail($row);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect()->route('register.lots.show', $withdrawn->household->lot_id)->with('status', 'The info pack date is withdrawn.');
    }

    /** A household added by mistake, refused while anything hangs off it (#186). */
    public function household(WithdrawRequest $request, int $household): RedirectResponse
    {
        $reason = $request->reason();

        $withdrawn = $this->withdrawals->withdrawHousehold($household, $reason);

        return redirect()->route('register.lots.show', $withdrawn->lot_id)->with('status', "Household {$withdrawn->label} is withdrawn.");
    }

    /** A lot added by mistake, with its households, refused while anything hangs off them (#186). */
    public function lot(WithdrawRequest $request, int $lot): RedirectResponse
    {
        $reason = $request->reason();

        $withdrawn = $this->withdrawals->withdrawLot($lot, $reason);

        return redirect()->route('register.overview')->with('status', "Lot {$withdrawn->lot_no} is withdrawn.");
    }
}
