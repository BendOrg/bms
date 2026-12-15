<?php

namespace Modules\Register\Register;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;

/** Who may manage the tenancies on a lot: an owner of it today, with the ability, who is not leaving. */
class OwnerTenancies
{
    /** The person's current, not withdrawn ownership of the lot. */
    public function ownershipOf(Contact $c, Lot $lot): ?LotOwner
    {
        $today = $this->today();

        return LotOwner::current()->where('lot_id', $lot->id)->where('contact_id', $c->id)
            ->where('owned_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $today))
            ->orderBy('id')->first();
    }

    public function mayManage(Contact $c, Lot $lot): bool
    {
        return Gate::forUser($c)->allows('manage-own-tenancies')
            && ! $c->isLeavingUser()
            && $this->ownershipOf($c, $lot) !== null;
    }

    /** Whether the stay overlaps any ownership of its lot by this person. */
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

    public function overlapsOwnership(Contact $c, Occupancy $o): bool
    {
        $lotId = $o->household()->value('lot_id');
        if ($lotId === null) {
            return false;
        }
        $movedIn = $o->moved_in->toDateString();

        return LotOwner::current()->where('lot_id', $lotId)->where('contact_id', $c->id)
            ->when($o->moved_out !== null, fn ($q) => $q->where('owned_from', '<', $o->moved_out->toDateString()))
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $movedIn))
            ->exists();
    }

    private function today(): string
    {
        return now()->timezone('Australia/Sydney')->toDateString();
    }
}
