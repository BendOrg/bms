<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Modules\Core\Models\Contact;
use Modules\Core\Values\Hours;
use Modules\Register\Api\OwnershipRecord;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Models\Entry;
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
    public function __construct(private readonly RegisterReader $register) {}

    /**
     * @param  ?Collection<int, Entry>  $entries  the period's entries when the caller has read them already
     *                                            (PeriodEntries::countingOrWorkedIn()); otherwise they are read here
     */
    public function read(Period $p, PeriodCalendar $calendar, ?Collection $entries = null): PeriodFacts
    {
        $expected = $calendar->containing($p->start);
        if ($expected->key() !== $p->key() || ! $expected->end->equalTo($p->end)) {
            throw new InvalidArgumentException('The period '.$p->start->toDateString().' to '.$p->end->toDateString()
                .' is not a work-hours period; the periods in force run '.$expected->label().'.');
        }
        $start = $p->start->toDateString();
        $end = $p->end->toDateString();

        $lots = $this->register->lots();
        $lotIds = array_map(fn ($lot) => $lot->id, $lots);

        $households = $this->register->households($lotIds);

        // The register gives each stay and ownership with its last day.
        $occupancies = collect($this->register->staysBetween($p->start, $p->end, array_keys($households)));
        $owners = collect($this->register->ownershipsBetween($p->start, $p->end, $lotIds));

        // to_date is the last day of the exemption.
        $exemptions = Exemption::current()
            ->where('from_date', '<=', $end)
            ->where(fn (Builder $q) => $q->whereNull('to_date')->orWhere('to_date', '>=', $start))
            ->orderBy('contact_id')->orderBy('from_date')->orderBy('id')
            ->get();

        $entries = $entries !== null
            ? $entries->filter(fn (Entry $entry): bool => PeriodEntries::counts($entry, $p))->values()
            : PeriodEntries::query($p)->with('task')->orderBy('id')->get();

        $personIds = $occupancies->pluck('contactId')
            ->merge($owners->pluck('contactId'))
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
        // Hours belong to people (ruling of 16 Dec 2026), so every current household's stays are read and
        // none is left out for itself. Households have no dates of their own: an organisation billed all
        // hours pays for each by the days someone lived in it, which the calculator counts from the stays
        // (ruling of 17 Dec 2026, #202).
        foreach ($lots as $lot) {
            $lotFacts[$lot->id] = new LotFact($lot->id, $lot->lotNo);
        }

        $personFacts = [];
        foreach ($people as $person) {
            $personFacts[$person->id] = new PersonFact($person->id, $person->name);
        }

        $stays = [];
        foreach ($occupancies as $stay) {
            if (! isset($personFacts[$stay->contactId])) {
                continue;
            }
            $stays[] = new StayFact(
                $stay->contactId,
                $households[$stay->householdId]->lotId,
                $stay->householdId,
                $stay->role,
                $stay->from,
                $stay->to,
                $stay->receivesBills,
            );
        }

        // Each owner's currency choice in force when the period starts, or on their first day as owner when later.
        $choices = CurrencyChoice::current()->whereIn('lot_owner_id', $owners->pluck('id')->all())
            ->where('effective_from', '<=', $end)
            ->orderBy('effective_from')->orderBy('id')->get()->groupBy('lot_owner_id');
        $currencyOf = function (OwnershipRecord $owner) use ($choices, $start): ?string {
            $on = max($start, $owner->from->toDateString());
            $inForce = ($choices[$owner->id] ?? collect())->filter(fn (CurrencyChoice $c) => $c->effective_from->toDateString() <= $on)->last();

            return $inForce?->currency;
        };

        $ownerships = [];
        foreach ($owners as $owner) {
            $contact = $contacts[$owner->contactId] ?? null;
            if ($contact === null) {
                continue;
            }
            $ownerships[] = new OwnershipFact(
                $owner->lotId,
                $owner->contactId,
                $contact->isOrganisation(),
                $contact->name,
                $owner->receivesInvoice,
                $owner->from,
                $owner->to,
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
            $hoursDone[$entry->credit_contact_id] = ($hoursDone[$entry->credit_contact_id] ?? Hours::zero())->plus($entry->hoursValue());
        }
        $hoursDone = array_map(fn (Hours $hours): float => $hours->toFloat(), $hoursDone);

        // What the organisations among the owners have arranged, as in force on the period's first day (#408, #451).
        $organisationIds = array_values(array_unique(array_map(
            fn (OwnershipFact $o): int => $o->contactId,
            array_filter($ownerships, fn (OwnershipFact $o): bool => $o->isOrganisation),
        )));
        $deals = OrgDeals::inForceOn($p->start, $organisationIds);

        return new PeriodFacts($p, $lotFacts, $personFacts, $stays, $ownerships, $exemptionFacts, $hoursDone,
            OrgDeals::since($deals, OrgArrangement::Deal), OrgDeals::since($deals, OrgArrangement::Exempt));
    }

    /** @return ($date is null ? null : CarbonImmutable) */
    private function day(?CarbonInterface $date): ?CarbonImmutable
    {
        return $date === null ? null : CarbonImmutable::parse($date->toDateString())->startOfDay();
    }
}
