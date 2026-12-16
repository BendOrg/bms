<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CurrencyChoice;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Obligations\Facts\ExemptionFact;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\Facts\PersonFact;
use Modules\WorkHours\Obligations\Facts\StayFact;
use Modules\WorkHours\Reports\PeriodEntries;

/**
 * Reads one period's facts from the register and the work-hours records, one query per table.
 * Withdrawn rows are left out everywhere, except contacts: a withdrawn person's current rows still count (#201).
 */
final class PeriodFactsReader
{
    public function read(Period $p, PeriodCalendar $calendar): PeriodFacts
    {
        $expected = $calendar->containing($p->start);
        if ($expected->key() !== $p->key() || ! $expected->end->equalTo($p->end)) {
            throw new InvalidArgumentException('The period '.$p->start->toDateString().' to '.$p->end->toDateString()
                .' is not a work-hours period; the periods in force run '.$expected->label().'.');
        }
        $start = $p->start->toDateString();
        $end = $p->end->toDateString();

        $lots = Lot::current()->get()
            ->sort(fn (Lot $a, Lot $b): int => strnatcmp($a->lot_no, $b->lot_no) ?: $a->id <=> $b->id);
        $lotIds = $lots->pluck('id')->all();

        $households = Household::current()->whereIn('lot_id', $lotIds)->get()->keyBy('id');

        // moved_out and owned_to are the first day no longer there, so they overlap when after the start.
        $occupancies = Occupancy::current()
            ->whereIn('household_id', $households->keys()->all())
            ->where('moved_in', '<=', $end)
            ->where(fn (Builder $q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $start))
            ->orderBy('contact_id')->orderBy('moved_in')->orderBy('id')
            ->get();

        $owners = LotOwner::current()
            ->whereIn('lot_id', $lotIds)
            ->where('owned_from', '<=', $end)
            ->where(fn (Builder $q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $start))
            ->orderBy('lot_id')->orderBy('owned_from')->orderBy('id')
            ->get();

        // to_date is the last day of the exemption.
        $exemptions = Exemption::current()
            ->where('from_date', '<=', $end)
            ->where(fn (Builder $q) => $q->whereNull('to_date')->orWhere('to_date', '>=', $start))
            ->orderBy('contact_id')->orderBy('from_date')->orderBy('id')
            ->get();

        $entries = PeriodEntries::query($p)
            ->with('task')
            ->orderBy('id')
            ->get();

        $personIds = $occupancies->pluck('contact_id')
            ->merge($owners->pluck('contact_id'))
            ->merge($exemptions->pluck('contact_id'))
            ->merge($entries->pluck('credit_contact_id'))
            ->unique()->values()->all();
        // Not current(): a removed person stays in past periods as "Removed person N" (#76), and a withdrawn
        // contact keeps their stays, ownerships, exemptions and hours there, so their lot is not seen as empty (#201).
        // Their own rows above are still read only when current.
        $contacts = Contact::query()->whereIn('id', $personIds)->get()->keyBy('id');
        // An organisation owns lots but neither lives nor works anywhere.
        $people = $contacts->reject(fn (Contact $c): bool => $c->isOrganisation());

        $lotFacts = [];
        foreach ($lots as $lot) {
            // Hours belong to people, so no household is left out of the count (ruling of 16 Dec 2026).
            $lotFacts[$lot->id] = new LotFact($lot->id, $lot->lot_no, $households->where('lot_id', $lot->id)->count());
        }

        $personFacts = [];
        foreach ($people as $person) {
            $personFacts[$person->id] = new PersonFact($person->id, $person->name);
        }

        $stays = [];
        foreach ($occupancies as $occupancy) {
            if (! isset($personFacts[$occupancy->contact_id])) {
                continue;
            }
            $household = $households[$occupancy->household_id];
            $stays[] = new StayFact(
                $occupancy->contact_id,
                $household->lot_id,
                $household->id,
                $occupancy->role,
                $this->day($occupancy->moved_in),
                $this->lastDay($occupancy->moved_out),
                (bool) $occupancy->receives_bills,
            );
        }

        // Each owner's currency choice in force when the period starts, or on their first day as owner when later.
        $choices = CurrencyChoice::current()->whereIn('lot_owner_id', $owners->pluck('id')->all())
            ->where('effective_from', '<=', $end)
            ->orderBy('effective_from')->orderBy('id')->get()->groupBy('lot_owner_id');
        $currencyOf = function (LotOwner $owner) use ($choices, $start): ?string {
            $on = max($start, $owner->owned_from->toDateString());
            $inForce = ($choices[$owner->id] ?? collect())->filter(fn (CurrencyChoice $c) => $c->effective_from->toDateString() <= $on)->last();

            return $inForce?->currency;
        };

        $ownerships = [];
        foreach ($owners as $owner) {
            $contact = $contacts[$owner->contact_id] ?? null;
            if ($contact === null) {
                continue;
            }
            $ownerships[] = new OwnershipFact(
                $owner->lot_id,
                $owner->contact_id,
                $contact->isOrganisation(),
                $contact->name,
                (bool) $owner->receives_invoice,
                $this->day($owner->owned_from),
                $this->lastDay($owner->owned_to),
                $currencyOf($owner),
            );
        }

        $exemptionFacts = [];
        foreach ($exemptions as $exemption) {
            if (! isset($personFacts[$exemption->contact_id])) {
                continue;
            }
            $exemptionFacts[] = new ExemptionFact(
                $exemption->contact_id,
                $this->day($exemption->from_date),
                $exemption->to_date === null ? null : $this->day($exemption->to_date),
                (float) $exemption->share,
                $exemption->decision_ref,
            );
        }

        $hoursDone = [];
        foreach ($entries as $entry) {
            if ($entry->task === null || ! $entry->task->counts() || ! isset($personFacts[$entry->credit_contact_id])) {
                continue;
            }
            $hoursDone[$entry->credit_contact_id] = ($hoursDone[$entry->credit_contact_id] ?? 0.0) + (float) $entry->hours;
        }
        $hoursDone = array_map(fn (float $hours): float => round($hours, 2), $hoursDone);

        return new PeriodFacts($p, $lotFacts, $personFacts, $stays, $ownerships, $exemptionFacts, $hoursDone);
    }

    /** @return ($date is null ? null : CarbonImmutable) */
    private function day(?CarbonInterface $date): ?CarbonImmutable
    {
        return $date === null ? null : CarbonImmutable::parse($date->toDateString())->startOfDay();
    }

    /** The last day there, from the first day no longer there. */
    private function lastDay(?CarbonInterface $firstDayGone): ?CarbonImmutable
    {
        return $firstDayGone === null ? null : $this->day($firstDayGone)?->subDay();
    }
}
