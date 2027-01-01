<?php

namespace Modules\WorkHours\Obligations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\OwnershipRecord;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Models\CurrencyChoice;

/**
 * The owner who receives a lot's invoices chooses for themselves how they pay its work hours (#475), with no approval.
 * They give no date: a bill goes by the choice in force when its period starts, so the choice starts with the oldest
 * period not billed yet and counts for every bill still to come. What was billed keeps its currency.
 */
class OwnCurrency
{
    public const REPLACED = 'The owner chose again';

    public function __construct(
        private readonly RegisterReader $register,
        private readonly PeriodCalendar $calendar,
        private readonly BilledPeriods $billed,
    ) {}

    /** Whether the person chooses for this ownership: theirs, running today, and the one the invoices go to. */
    public function mayChoose(Contact $person, OwnershipRecord $owner): bool
    {
        $today = BendDate::todayString();

        return $owner->contactId === (int) $person->id && $owner->receivesInvoice
            && $owner->from->toDateString() <= $today && $owner->hasNotEndedBy($today)
            && ! $person->isLeavingUser() && Gate::forUser($person)->allows('manage-own-tenancies');
    }

    /** The first day the owner's choice counts from (Y-m-d). */
    public function startsOn(OwnershipRecord $owner): string
    {
        $open = $this->billed->openFrom() ?? $this->calendar->containing(BendDate::now())->start;

        return max($open->toDateString(), $owner->from->toDateString());
    }

    /** Records the choice; one that changes nothing is left alone, and one it replaces is withdrawn. */
    public function choose(Contact $person, int $ownerId, string $currency): OwnershipRecord
    {
        return DB::transaction(function () use ($person, $ownerId, $currency) {
            // Locked before the choices are read, so a double click records one (#193).
            $owner = $this->register->lockOwnership($ownerId) ?? abort(404);
            abort_unless($owner->contactId === (int) $person->id, 404);
            if (! $this->mayChoose($person, $owner)) {
                throw ValidationException::withMessages(['currency' => 'Only the owner who receives the invoices chooses the work hours currency.']);
            }
            $from = $this->startsOn($owner);
            $later = CurrencyChoice::current()->where('lot_owner_id', $owner->id)->where('effective_from', '>', $from)->lockForUpdate()->get();
            if ($later->isEmpty() && CurrencyChoice::inForce($owner->id, $from)?->currency === $currency) {
                return $owner;
            }

            CurrencyChoice::current()->where('lot_owner_id', $owner->id)->where('effective_from', $from)->lockForUpdate()->get()
                ->concat($later)->each(fn (CurrencyChoice $choice) => $choice->withdraw(self::REPLACED));
            $choice = new CurrencyChoice;
            $choice->lot_owner_id = $owner->id;
            $choice->currency = $currency;
            $choice->effective_from = $from;
            $choice->save();

            return $owner;
        }, 3);
    }
}
