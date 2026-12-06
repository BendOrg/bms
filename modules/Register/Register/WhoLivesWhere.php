<?php

namespace Modules\Register\Register;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Modules\Core\Models\Contact;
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
        $day = $this->day($on);

        $ids = Occupancy::current()
            ->where('person_id', $person->id)
            ->where('moved_in', '<=', $day)
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $day))
            ->pluck('household_id');

        return Household::current()->whereIn('id', $ids)->orderBy('id')->get();
    }

    /** @return Collection<int, Occupancy> */
    public function residentsOf(Household $household, CarbonInterface $on): Collection
    {
        $day = $this->day($on);

        return Occupancy::current()
            ->with('person')
            ->where('household_id', $household->id)
            ->where('moved_in', '<=', $day)
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $day))
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, LotOwner> */
    public function ownersOf(Lot $lot, CarbonInterface $on): Collection
    {
        $day = $this->day($on);

        return LotOwner::current()
            ->with(['person', 'organisation.contact'])
            ->where('lot_id', $lot->id)
            ->where('owned_from', '<=', $day)
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $day))
            ->orderBy('id')
            ->get();
    }

    /**
     * Everyone living in any household on the day, grouped by household id.
     *
     * @return Collection<int, Collection<int, Occupancy>>
     */
    public function residentsByHousehold(CarbonInterface $on): Collection
    {
        $day = $this->day($on);

        return Occupancy::current()
            ->with('person')
            ->where('moved_in', '<=', $day)
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $day))
            ->orderBy('id')
            ->get()
            ->groupBy('household_id');
    }

    /**
     * Every owner of any lot on the day, grouped by lot id.
     *
     * @return Collection<int, Collection<int, LotOwner>>
     */
    public function ownersByLot(CarbonInterface $on): Collection
    {
        $day = $this->day($on);

        return LotOwner::current()
            ->with(['person', 'organisation.contact'])
            ->where('owned_from', '<=', $day)
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $day))
            ->orderBy('id')
            ->get()
            ->groupBy('lot_id');
    }

    /**
     * Lots the user's person lives on, sits for or owns today.
     *
     * @return list<int>
     */
    public function visibleLotIds(Contact $user): array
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

        return Lot::current()
            ->whereIn('id', $livedLots->merge($ownedLots)->unique())
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** The Bend local date of a moment, without touching the caller's object. */
    private function day(CarbonInterface $on): string
    {
        return CarbonImmutable::instance($on)->timezone('Australia/Sydney')->toDateString();
    }
}
