<?php

namespace Modules\Register\Occupancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Logins\WorkingLogin;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;

/**
 * The stays that wait for someone (#452): one a person recorded for themselves and nobody has confirmed, and one past
 * its expected end that nobody has ended. The lot's owners settle them; the officers settle those of a lot whose owners
 * cannot, such as an organisation without a log-in.
 */
final class StaysToSettle
{
    public function __construct(private readonly OwnerTenancies $tenancies) {}

    /**
     * The lot's owners today who can log in and settle this stay: never the person staying, nor for another owner's stay.
     *
     * @return Collection<int, Contact>
     */
    public function ownersFor(Occupancy $stay): Collection
    {
        $lot = Lot::current()->find($stay->household()->value('lot_id'));
        if ($lot === null) {
            return collect();
        }
        $ownerIds = $this->tenancies->ownerIdsOf($lot);
        if (in_array((int) $stay->getAttribute('contact_id'), $ownerIds, true)) {
            return collect();
        }

        return WorkingLogin::query()->whereKey($ownerIds)->orderBy('id')->get()
            ->filter(fn (Contact $owner): bool => $this->tenancies->mayManage($owner, $lot))->values()->toBase();
    }

    /** The unchecked record of a stay someone recorded for themselves, which confirming it checks; null when there is none. */
    public function awaiting(Occupancy $stay): ?OwnerChange
    {
        if (! $stay->getAttribute('self_declared')) {
            return null;
        }

        return OwnerChange::query()->unchecked()->where('kind', 'declared_stay')->where('occupancy_id', $stay->id)->orderBy('id')->first();
    }

    /** @return Collection<int, Occupancy> the stays nobody has confirmed, on lots this person owns and may settle */
    public function toConfirmBy(Contact $owner): Collection
    {
        return $this->onLotsOf($owner, $this->toConfirm());
    }

    public function toConfirm(): Builder
    {
        return Occupancy::current()->where('self_declared', true)->notEndedBy(BendDate::todayString())
            ->whereIn('id', OwnerChange::query()->unchecked()->where('kind', 'declared_stay')->select('occupancy_id'));
    }

    /** @return Collection<int, Occupancy> the stays past their expected end, on lots this person owns and may settle */
    public function pastEndFor(Contact $owner): Collection
    {
        return $this->onLotsOf($owner, $this->pastEnd());
    }

    /** @return Collection<int, Occupancy> the stays past their expected end on lots where no owner can settle them */
    public function pastEndForOfficers(): Collection
    {
        return $this->pastEnd()->whereIn('household_id', Household::current()->select('id'))
            ->with(['contact', 'household.lot'])->orderBy('expected_until')->orderBy('id')->get()
            ->filter(fn (Occupancy $stay): bool => $this->ownersFor($stay)->isEmpty())->values()->toBase();
    }

    /**
     * Stays nobody has ended whose last expected day is over.
     *
     * @return Builder<Occupancy>
     */
    public function pastEnd(): Builder
    {
        return Occupancy::current()->stays()->whereNull('moved_out')->where('expected_until', '<', BendDate::todayString());
    }

    /**
     * @param  Builder<Occupancy>  $stays
     * @return Collection<int, Occupancy>
     */
    private function onLotsOf(Contact $owner, Builder $stays): Collection
    {
        if (Gate::forUser($owner)->denies('manage-own-tenancies') || $owner->isLeavingUser()) {
            return collect();
        }
        $lots = Lot::current()->whereIn('id', LotOwner::current()->where('contact_id', $owner->id)->owningOn(BendDate::todayString())->select('lot_id'))->select('id');

        return $stays->where('contact_id', '!=', $owner->id)
            ->whereIn('household_id', Household::current()->whereIn('lot_id', $lots)->select('id'))
            ->with(['contact', 'household.lot'])->orderBy('id')->get()
            ->filter(fn (Occupancy $stay): bool => $this->tenancies->mayActOn($owner, $stay))->values()->toBase();
    }
}
