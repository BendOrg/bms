<?php

namespace Modules\Register\Register;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Person;

/**
 * Who lives where, and who owns what, on a given day. Dates are Bend local dates.
 * An end date is the first day the person is no longer there, so a same-day move
 * puts the person in one place only.
 */
class WhoLivesWhere
{
    /** @return Collection<int, Household> */
    public function householdsOf(Person $person, CarbonInterface $on): Collection
    {
        $ids = Occupancy::current()
            ->where('person_id', $person->id)
            ->where('moved_in', '<=', $on->toDateString())
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $on->toDateString()))
            ->pluck('household_id');

        return Household::current()->whereIn('id', $ids)->orderBy('id')->get();
    }

    /** @return Collection<int, Occupancy> */
    public function residentsOf(Household $household, CarbonInterface $on): Collection
    {
        return Occupancy::current()
            ->with('person')
            ->where('household_id', $household->id)
            ->where('moved_in', '<=', $on->toDateString())
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $on->toDateString()))
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, LotOwner> */
    public function ownersOf(Lot $lot, CarbonInterface $on): Collection
    {
        return LotOwner::current()
            ->with(['person', 'organisation.contact'])
            ->where('lot_id', $lot->id)
            ->where('owned_from', '<=', $on->toDateString())
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $on->toDateString()))
            ->orderBy('id')
            ->get();
    }

    /**
     * Lots the user's person lives on, sits for or owns today.
     *
     * @return list<int>
     */
    public function visibleLotIds(User $user): array
    {
        $person = $user->person;
        if ($person === null || $person->withdrawn_at !== null) {
            return [];
        }

        $today = now()->timezone('Australia/Sydney')->toDateString();

        $lived = Occupancy::current()
            ->where('person_id', $person->id)
            ->where('moved_in', '<=', $today)
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today))
            ->pluck('household_id');

        $livedLots = Household::current()->whereIn('id', $lived)->pluck('lot_id');

        $ownedLots = LotOwner::current()
            ->where('person_id', $person->id)
            ->where('owned_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $today))
            ->pluck('lot_id');

        return $livedLots->merge($ownedLots)->unique()->sort()->values()->map(fn ($id) => (int) $id)->all();
    }
}
