<?php

namespace Modules\Register\Occupancy;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;

/** Who may manage the tenancies on a lot: an owner of it today, with the ability, who is not leaving. */
class OwnerTenancies
{
    /** The person's current, not withdrawn ownership of the lot. */
    public function ownershipOf(Contact $c, Lot $lot): ?LotOwner
    {
        return $this->owningToday($lot)->where('contact_id', $c->id)->orderBy('id')->first();
    }

    /** The day the person's ownership of the lot running today began, or null when they do not own it today. */
    public function ownerSince(Contact $c, Lot $lot): ?CarbonImmutable
    {
        $from = $this->ownershipOf($c, $lot)?->getAttribute('owned_from');

        return $from instanceof CarbonInterface ? $from->toImmutable() : null;
    }

    /**
     * The people who own the lot today, as contact ids: one query, so a page that checks many stays of the
     * lot (see mayActOnAmong) needs none per stay.
     *
     * @return list<int>
     */
    public function ownerIdsOf(Lot $lot): array
    {
        return $this->owningToday($lot)->distinct()->pluck('contact_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function mayManage(Contact $c, Lot $lot): bool
    {
        return Gate::forUser($c)->allows('manage-own-tenancies')
            && ! $c->isLeavingUser()
            && $this->ownershipOf($c, $lot) !== null;
    }

    /** Any stay on the lot, unless it is another current owner's: only that owner or an officer ends it. */
    public function mayActOn(Contact $owner, Occupancy $stay): bool
    {
        $lot = Lot::query()->find($stay->household()->value('lot_id'));
        if ($lot === null || $stay->contact_id === $owner->id) {
            return true;
        }
        $other = Contact::query()->find($stay->contact_id);

        return $other === null || $this->ownershipOf($other, $lot) === null;
    }

    /**
     * As mayActOn, for a stay on the lot whose owners today are $lotOwnerIds (from ownerIdsOf). Reads the
     * stay's contact relation, so load it with the stays.
     *
     * @param  list<int>  $lotOwnerIds
     */
    public function mayActOnAmong(Contact $owner, Occupancy $stay, array $lotOwnerIds): bool
    {
        return $stay->contact_id === $owner->id
            || $stay->contact === null
            || ! in_array($stay->contact_id, $lotOwnerIds, true);
    }

    /** Whether the stay overlaps any ownership of its lot by this person. */
    public function overlapsOwnership(Contact $c, Occupancy $o): bool
    {
        $lotId = $o->household()->value('lot_id');
        if ($lotId === null) {
            return false;
        }
        $movedIn = $o->moved_in->toDateString();

        return LotOwner::current()->where('lot_id', $lotId)->where('contact_id', $c->id)
            ->when($o->moved_out !== null, fn ($q) => $q->where('owned_from', '<', $o->moved_out->toDateString()))
            ->notEndedBy($movedIn)
            ->exists();
    }

    /**
     * The person's ownerships of the lot, past and present (not withdrawn): one query, so a page that checks
     * many stays of the lot (see overlapsAmong) needs none per stay.
     *
     * @return Collection<int, LotOwner>
     */
    public function ownershipsOn(Contact $c, Lot $lot): Collection
    {
        return LotOwner::current()->where('lot_id', $lot->id)->where('contact_id', $c->id)->get();
    }

    /**
     * As overlapsOwnership, for a stay on the lot whose ownerships by the person were read with ownershipsOn.
     *
     * @param  Collection<int, LotOwner>  $ownerships
     */
    public function overlapsAmong(Occupancy $o, Collection $ownerships): bool
    {
        $movedIn = $o->moved_in->toDateString();
        $movedOut = $o->moved_out?->toDateString();

        return $ownerships->contains(fn (LotOwner $l) => ($movedOut === null || $l->owned_from->toDateString() < $movedOut)
            && $l->hasNotEndedBy($movedIn));
    }

    /**
     * Whether the owner may withdraw the stay themselves (#183): it began during one of their ownerships of
     * its lot, has not ended by today and has no final account. Anything else, history from before them, an
     * ended stay or one whose final account is with Finance, is the officers' to withdraw.
     */
    public function mayWithdraw(Contact $c, Occupancy $o): bool
    {
        $lot = Lot::query()->find($o->household()->value('lot_id'));

        return $lot !== null && $this->mayWithdrawAmong($o, $this->ownershipsOn($c, $lot), $this->withFinalAccounts([$o->id]));
    }

    /**
     * As mayWithdraw, for a stay on the lot whose ownerships by the person were read with ownershipsOn, and
     * the stays with a final account with withFinalAccounts.
     *
     * @param  Collection<int, LotOwner>  $ownerships
     * @param  list<int>  $withFinal
     */
    public function mayWithdrawAmong(Occupancy $o, Collection $ownerships, array $withFinal): bool
    {
        return ($o->moved_out === null || $o->moved_out->toDateString() > $this->today())
            && ! in_array($o->id, $withFinal, true)
            && $this->beganDuring($o->moved_in->toDateString(), $ownerships);
    }

    /**
     * Whether a record that starts on the day began during one of these ownerships. Used for stays and for
     * household agent records alike: an owner changes only what began in their time (#183).
     *
     * @param  Collection<int, LotOwner>  $ownerships
     */
    public function beganDuring(string $day, Collection $ownerships): bool
    {
        return $ownerships->contains(fn (LotOwner $l) => $l->isOwningOn($day));
    }

    /**
     * Which of these stays have a final account that is not withdrawn, done or not.
     *
     * @param  list<int>  $occupancyIds
     * @return list<int>
     */
    public function withFinalAccounts(array $occupancyIds): array
    {
        return FinalAccount::current()->whereIn('occupancy_id', $occupancyIds)
            ->distinct()->pluck('occupancy_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @return Builder<LotOwner> */
    private function owningToday(Lot $lot): Builder
    {
        $today = $this->today();

        return LotOwner::current()->where('lot_id', $lot->id)->owningOn($today);
    }

    private function today(): string
    {
        return BendDate::todayString();
    }
}
