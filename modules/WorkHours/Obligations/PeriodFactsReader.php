<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Organisation;
use Modules\Register\Models\Person;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Obligations\Facts\ExemptionFact;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\Facts\PersonFact;
use Modules\WorkHours\Obligations\Facts\StayFact;

/**
 * Reads one period's facts from the register and the work-hours records, one query per table.
 * Withdrawn rows are left out everywhere.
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
            ->orderBy('person_id')->orderBy('moved_in')->orderBy('id')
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
            ->orderBy('person_id')->orderBy('from_date')->orderBy('id')
            ->get();

        $entries = Entry::current()
            ->where(fn (Builder $q) => $q->where('count_in_period', $start)
                ->orWhere(fn (Builder $q) => $q->whereNull('count_in_period')->whereBetween('work_date', [$start, $end])))
            ->with('task')
            ->orderBy('id')
            ->get();

        $organisations = Organisation::current()
            ->whereIn('id', $owners->pluck('organisation_id')->filter()->unique()->values()->all())
            ->get()->keyBy('id');

        $personIds = $occupancies->pluck('person_id')
            ->merge($owners->pluck('person_id')->filter())
            ->merge($exemptions->pluck('person_id'))
            ->merge($entries->pluck('credit_person_id'))
            ->unique()->values()->all();
        $people = Person::current()->whereIn('id', $personIds)->get()->keyBy('id');

        $lotFacts = [];
        foreach ($lots as $lot) {
            $workHourHouseholds = $households->where('lot_id', $lot->id)->where('does_work_hours', true)->count();
            $lotFacts[$lot->id] = new LotFact($lot->id, $lot->lot_no, $lot->street_no, $workHourHouseholds);
        }

        $personFacts = [];
        foreach ($people as $person) {
            $personFacts[$person->id] = new PersonFact($person->id, $person->name(), $this->day($person->birth_date));
        }

        $stays = [];
        foreach ($occupancies as $occupancy) {
            if (! isset($personFacts[$occupancy->person_id])) {
                continue;
            }
            $household = $households[$occupancy->household_id];
            $stays[] = new StayFact(
                $occupancy->person_id,
                $household->lot_id,
                $household->id,
                $occupancy->role,
                $this->day($occupancy->moved_in),
                $this->lastDay($occupancy->moved_out),
            );
        }

        $ownerships = [];
        foreach ($owners as $owner) {
            $name = $owner->person_id !== null
                ? ($personFacts[$owner->person_id] ?? null)?->name
                : ($organisations[$owner->organisation_id] ?? null)?->name;
            if ($name === null) {
                continue;
            }
            $ownerships[] = new OwnershipFact(
                $owner->lot_id,
                $owner->person_id,
                $owner->organisation_id,
                $name,
                (bool) $owner->receives_invoice,
                $this->day($owner->owned_from),
                $this->lastDay($owner->owned_to),
            );
        }

        $exemptionFacts = [];
        foreach ($exemptions as $exemption) {
            if (! isset($personFacts[$exemption->person_id])) {
                continue;
            }
            $exemptionFacts[] = new ExemptionFact(
                $exemption->person_id,
                $this->day($exemption->from_date),
                $exemption->to_date === null ? null : $this->day($exemption->to_date),
                (float) $exemption->share,
                $exemption->decision_ref,
            );
        }

        $hoursDone = [];
        foreach ($entries as $entry) {
            if ($entry->task === null || ! $entry->task->counts() || ! isset($personFacts[$entry->credit_person_id])) {
                continue;
            }
            $hoursDone[$entry->credit_person_id] = ($hoursDone[$entry->credit_person_id] ?? 0.0) + (float) $entry->hours;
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
