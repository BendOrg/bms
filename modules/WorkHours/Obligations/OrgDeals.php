<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\OrgDeal;

/** The deal record of organisations that pool their lots' hours (#408): who may pool from when, and the rules for changing it. */
class OrgDeals
{
    public function __construct(private readonly BilledPeriods $billed) {}

    /**
     * Of the given contacts, those whose choice in force on the day is yes, each with the from_date of that row.
     * Static, so the period facts reader can ask without depending on this class, whose writers need
     * BilledPeriods, which in turn reads the period facts: a loop the container cannot build.
     *
     * @param  list<int>  $contactIds
     * @return array<int, CarbonImmutable>
     */
    public static function poolingOn(CarbonImmutable $day, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }

        $inForce = [];
        $rows = OrgDeal::query()->current()->whereIn('contact_id', $contactIds)
            ->where('from_date', '<=', $day->toDateString())
            ->orderBy('from_date')->orderBy('id')->get();
        foreach ($rows as $row) {
            $inForce[$row->contact_id] = $row;
        }

        $pooling = [];
        foreach ($inForce as $contactId => $row) {
            if ($row->pools) {
                $pooling[(int) $contactId] = CarbonImmutable::parse($row->from_date)->startOfDay();
            }
        }

        return $pooling;
    }

    public function add(Contact $by, Contact $organisation, CarbonImmutable $from, bool $pools, string $decisionRef, ?string $notes): OrgDeal
    {
        if (! $organisation->isOrganisation()) {
            throw ValidationException::withMessages(['contact_id' => 'Only an organisation can have a work hours deal.']);
        }
        if (trim($decisionRef) === '') {
            throw ValidationException::withMessages(['decision_ref' => 'Name the decision behind the deal.']);
        }
        $this->refuseBilled($from, 'from_date', 'A deal from '.$from->format('j F Y'));

        return DB::transaction(function () use ($by, $organisation, $from, $pools, $decisionRef, $notes): OrgDeal {
            $deal = new OrgDeal;
            $deal->contact_id = $organisation->id;
            $deal->from_date = $from->toDateString();
            $deal->pools = $pools;
            $deal->decision_ref = trim($decisionRef);
            $deal->notes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;
            $deal->created_by = $by->id;
            $deal->save();

            return $deal;
        });
    }

    public function withdraw(Contact $by, OrgDeal $deal, string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for withdrawing the deal.']);
        }
        // Keyed to the reason, the withdraw pop-up's one field, so the reopened pop-up shows the refusal.
        $this->refuseBilled(CarbonImmutable::parse($deal->from_date)->startOfDay(), 'reason', 'Withdrawing this deal');

        DB::transaction(function () use ($by, $deal, $reason): void {
            // Read the row again under a lock: a second click or a stale page must not overwrite the first withdrawal.
            $fresh = OrgDeal::query()->lockForUpdate()->findOrFail($deal->id);
            if ($fresh->withdrawn_at !== null) {
                throw ValidationException::withMessages(['reason' => 'This change was already withdrawn.']);
            }
            $deal->withdrawn_at = CarbonImmutable::now();
            $deal->withdrawn_by = $by->id;
            $deal->withdrawal_reason = trim($reason);
            $deal->save();
        });
    }

    /** Refuses a change taking effect on or before the last day of a billed period. */
    private function refuseBilled(CarbonImmutable $from, string $field, string $what): void
    {
        $bill = $this->billed->billedWithin($from, null);
        if ($bill !== null) {
            $this->billed->refuse($bill, $field, $what);
        }
    }
}
