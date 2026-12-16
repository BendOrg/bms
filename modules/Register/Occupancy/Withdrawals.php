<?php

namespace Modules\Register\Occupancy;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;

/**
 * Withdrawing a household or a lot that was added by mistake (#186). It is refused while anything that is
 * not withdrawn hangs off it, past records included: those are withdrawn first, each with its own reason.
 * A lot is withdrawn with its households, since every lot keeps at least one.
 */
class Withdrawals
{
    /** @return list<string> why the household cannot be withdrawn; empty when it can */
    public function householdBlockers(Household $household, bool $withItsLot = false): array
    {
        $blockers = [];
        if (Occupancy::current()->where('household_id', $household->id)->exists()) {
            $blockers[] = "Someone lives or lived in household {$household->label}. Withdraw their stays first, or end them if they really lived there.";
        }
        if (HouseholdAgent::current()->where('household_id', $household->id)->exists()) {
            $blockers[] = "Household {$household->label} has a managing agent on record. Withdraw it first.";
        }
        if (ElectricityAgreement::current()->where('household_id', $household->id)->exists()) {
            $blockers[] = "Household {$household->label} has an information pack date on record. Withdraw it first.";
        }
        if (PolicySignature::current()->where('household_id', $household->id)->exists()) {
            $blockers[] = "Household {$household->label} has a signed agreement on record. Withdraw it first.";
        }
        if (! $withItsLot && ! Household::current()->where('lot_id', $household->lot_id)->whereKeyNot($household->id)->exists()) {
            $blockers[] = "Household {$household->label} is the lot's only household, and every lot keeps one. Withdraw the lot instead if it was added by mistake.";
        }

        return $blockers;
    }

    /** @return list<string> why the lot cannot be withdrawn; empty when it can */
    public function lotBlockers(Lot $lot): array
    {
        $blockers = [];
        if (LotOwner::current()->where('lot_id', $lot->id)->exists()) {
            $blockers[] = "Lot {$lot->lot_no} has an owner on record. Withdraw the ownership first, or end it if they really owned it.";
        }
        foreach (Household::current()->where('lot_id', $lot->id)->orderBy('id')->get() as $household) {
            array_push($blockers, ...$this->householdBlockers($household, withItsLot: true));
        }

        return $blockers;
    }

    public function withdrawHousehold(int $householdId, string $reason): Household
    {
        return DB::transaction(function () use ($householdId, $reason) {
            $household = Household::current()->lockForUpdate()->findOrFail($householdId);
            Household::current()->where('lot_id', $household->lot_id)->lockForUpdate()->get();
            $this->refuseIf($this->householdBlockers($household));
            $household->withdraw($reason);

            return $household;
        }, 3);
    }

    public function withdrawLot(int $lotId, string $reason): Lot
    {
        return DB::transaction(function () use ($lotId, $reason) {
            $lot = Lot::current()->lockForUpdate()->findOrFail($lotId);
            $households = Household::current()->where('lot_id', $lot->id)->lockForUpdate()->get();
            $this->refuseIf($this->lotBlockers($lot));
            foreach ($households as $household) {
                $household->withdraw('Its lot was withdrawn: '.$reason);
            }
            $lot->withdraw($reason);

            return $lot;
        }, 3);
    }

    /** @param list<string> $blockers */
    private function refuseIf(array $blockers): void
    {
        if ($blockers !== []) {
            throw ValidationException::withMessages(['reason' => $blockers]);
        }
    }
}
