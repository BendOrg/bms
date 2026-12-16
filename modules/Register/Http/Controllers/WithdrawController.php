<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Register\Models\CurrencyChoice;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Register\Moves;
use Modules\Register\Register\Withdrawals;

/**
 * Wrong entries are withdrawn with a reason (ruling 1), never deleted. An occupancy, an ownership or an
 * Electricity Agreement that ended is ended with a date instead; withdrawing is for entries that should
 * never have been made.
 */
class WithdrawController extends Controller
{
    /** The occupancy, and its final account if one is still open, go together. */
    public function occupancy(Request $request, int $occupancy): RedirectResponse
    {
        Gate::authorize('edit-register');
        $reason = $this->reason($request);

        $withdrawn = app(Moves::class)->withdrawStay($occupancy, $reason);

        return redirect("/register/lots/{$withdrawn->household->lot_id}")
            ->with('status', "{$withdrawn->contact->name} in {$withdrawn->household->label} is withdrawn.");
    }

    public function owner(Request $request, int $owner): RedirectResponse
    {
        Gate::authorize('edit-register');
        $reason = $this->reason($request);

        $withdrawn = DB::transaction(function () use ($owner, $reason) {
            $fresh = LotOwner::current()->lockForUpdate()->findOrFail($owner);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect("/register/lots/{$withdrawn->lot_id}")->with('status', 'The ownership is withdrawn.');
    }

    public function signature(Request $request, int $signature): RedirectResponse
    {
        Gate::authorize('record-signatures');
        $reason = $this->reason($request);

        $withdrawn = DB::transaction(function () use ($signature, $reason) {
            $fresh = PolicySignature::current()->with(['household', 'version.policy'])->lockForUpdate()->findOrFail($signature);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        $title = $withdrawn->version->policy->title;

        return redirect($withdrawn->household ? "/register/lots/{$withdrawn->household->lot_id}" : '/register')
            ->with('status', "The signature of the {$title} is withdrawn.");
    }

    public function infoPack(Request $request, int $row): RedirectResponse
    {
        Gate::authorize('edit-register');
        $reason = $this->reason($request);

        $withdrawn = DB::transaction(function () use ($row, $reason) {
            $fresh = ElectricityAgreement::current()->with('household')->lockForUpdate()->findOrFail($row);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect("/register/lots/{$withdrawn->household->lot_id}")->with('status', 'The info pack date is withdrawn.');
    }

    public function currencyChoice(Request $request, int $choice): RedirectResponse
    {
        Gate::authorize('edit-register');
        $reason = $this->reason($request);

        $withdrawn = DB::transaction(function () use ($choice, $reason) {
            $fresh = CurrencyChoice::current()->with('lotOwner')->lockForUpdate()->findOrFail($choice);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect("/register/lots/{$withdrawn->lotOwner->lot_id}")->with('status', 'The currency choice is withdrawn.');
    }

    /** A household added by mistake, refused while anything hangs off it (#186). */
    public function household(Request $request, int $household): RedirectResponse
    {
        Gate::authorize('edit-register');
        $reason = $this->reason($request);

        $withdrawn = app(Withdrawals::class)->withdrawHousehold($household, $reason);

        return redirect("/register/lots/{$withdrawn->lot_id}")->with('status', "Household {$withdrawn->label} is withdrawn.");
    }

    /** A lot added by mistake, with its households, refused while anything hangs off them (#186). */
    public function lot(Request $request, int $lot): RedirectResponse
    {
        Gate::authorize('edit-register');
        $reason = $this->reason($request);

        $withdrawn = app(Withdrawals::class)->withdrawLot($lot, $reason);

        return redirect('/register')->with('status', "Lot {$withdrawn->lot_no} is withdrawn.");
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
}
