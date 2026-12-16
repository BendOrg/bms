<?php

namespace Modules\WorkHours\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Household;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFacts;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\PersonLine;
use Modules\WorkHours\Obligations\WorkHoursRules;

/**
 * The work hours of each household a viewer may see for a period. The figures come from the period overview the
 * GM reports use, so they agree with the bill. An owner of a lot sees every household's totals on it, and the
 * vacant lot share; someone whose home is in a household also sees its people; a reader of the GM reports sees
 * both everywhere. "Left" is the hours not yet worked, owed less done and never below zero; it is not what is billed.
 */
class HouseholdHours
{
    public const VACANT_LABEL = 'Vacant lot share';

    public function __construct(
        private readonly PeriodCalendar $calendar,
        private readonly PeriodFactsReader $reader,
        private readonly PolicySettings $settings,
    ) {}

    /** @return list<HouseholdFigures> in lot order, each lot's households by label, its vacant share last */
    public function for(Period $period, Contact $viewer, ?int $lotId = null, bool $ownOnly = false): array
    {
        // A leaving user sees only their own hours; on one lot, a viewer with no tie to it and no reports sees nothing.
        // Either way there is nothing to read.
        if ($viewer->isLeavingUser() || ($lotId !== null && ! $this->mayShowLot($period, $viewer, $lotId, $ownOnly))) {
            return [];
        }

        $rules = WorkHoursRules::forPeriod($period, $this->settings);

        return $this->fromFacts($rules, $this->reader->read($period, $this->calendar), $viewer, $lotId, $ownOnly);
    }

    /**
     * As for(), from the rules and facts of the period that the caller has already read (My hours reads them for
     * the person's own figures), so they are not read twice.
     *
     * @return list<HouseholdFigures>
     */
    public function fromFacts(WorkHoursRules $rules, PeriodFacts $facts, Contact $viewer, ?int $lotId = null, bool $ownOnly = false): array
    {
        if ($viewer->isLeavingUser()) {
            return [];
        }

        $overview = (new ObligationCalculator($rules))->overview($facts);

        // With $ownOnly (My hours) a reader of the reports gets nothing extra: only their own lots and homes.
        $readsAll = ! $ownOnly && Gate::forUser($viewer)->allows('view-wh-reports');
        $owns = $this->lotsOwned($facts, $viewer->id);
        $homes = $this->homes($facts, $viewer->id);

        /** @var list<array{lot: LotFact, households: list<array{id: int, members: list<PersonLine>, lives: bool}>, vacant: list<PersonLine>}> $shownLots */
        $shownLots = [];
        foreach ($overview->lots as $line) {
            $lot = $line->lot;
            if ($lotId !== null && $lot->id !== $lotId) {
                continue;
            }
            $owner = $readsAll || isset($owns[$lot->id]);

            $members = [];
            $vacant = [];
            foreach ($line->people as $person) {
                if ($person->vacantOwner) {
                    $vacant[] = $person;
                } else {
                    // PersonLine::householdId is ?int, but a resident's line always carries one; the cast only narrows the type.
                    $members[(int) $person->householdId][] = $person;
                }
            }

            $households = [];
            foreach ($members as $householdId => $people) {
                $lives = $readsAll || isset($homes[$householdId]);
                if ($owner || $lives) {
                    $households[] = ['id' => $householdId, 'members' => $people, 'lives' => $lives];
                }
            }
            $shownLots[] = ['lot' => $lot, 'households' => $households, 'vacant' => $owner ? $vacant : []];
        }

        $householdIds = array_merge([], ...array_map(fn (array $shown): array => array_column($shown['households'], 'id'), $shownLots));
        $labels = $householdIds === [] ? [] : Household::query()->whereIn('id', $householdIds)->pluck('label', 'id')->all();
        $label = fn (int $householdId): string => (string) ($labels[$householdId] ?? '');

        $figures = [];
        foreach ($shownLots as $shown) {
            $lot = $shown['lot'];
            $households = $shown['households'];
            usort($households, fn (array $a, array $b): int => strnatcmp($label($a['id']), $label($b['id'])) ?: $a['id'] <=> $b['id']);
            foreach ($households as $household) {
                $people = array_map($this->person(...), $household['members']);
                $owed = $this->sum($people, 'owed');
                $done = $this->sum($people, 'done');
                // Where a household shares its hours, one person's spare hours cover another's.
                $left = $rules->householdOffset ? $this->left($owed, $done) : $this->sum($people, 'left');
                // A line with nothing owed and nothing done (a visitor, say) adds nothing, so it is not listed.
                // The household itself still shows, even when no line is left.
                $listed = array_values(array_filter($people, fn (PersonFigures $p): bool => $p->owed != 0.0 || $p->done != 0.0));
                $figures[] = new HouseholdFigures($household['id'], $label($household['id']), $lot->id, $lot->lotNo,
                    $owed, $done, $left, $household['lives'] ? $listed : null);
            }
            if ($shown['vacant'] !== []) {
                $shares = array_map($this->person(...), $shown['vacant']);
                $figures[] = new HouseholdFigures(null, self::VACANT_LABEL, $lot->id, $lot->lotNo,
                    $this->sum($shares, 'owed'), $this->sum($shares, 'done'), $this->sum($shares, 'left'), null);
            }
        }

        return $figures;
    }

    /**
     * Whether the viewer could see any figure on the lot in the period: a reader of the reports (unless own only),
     * an owner of the lot in the period, or someone whose home was in one of its households. Read the way the
     * period's facts are read, so a viewer this turns away would have got nothing anyway.
     */
    private function mayShowLot(Period $period, Contact $viewer, int $lotId, bool $ownOnly): bool
    {
        if (! $ownOnly && Gate::forUser($viewer)->allows('view-wh-reports')) {
            return true;
        }
        $start = $period->start->toDateString();
        $end = $period->end->toDateString();

        return LotOwner::current()->where('lot_id', $lotId)->where('contact_id', $viewer->id)
            ->where('owned_from', '<=', $end)
            ->where(fn (Builder $q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $start))
            ->exists()
            || $this->homesIn($period, $viewer->id)
                ->whereIn('household_id', Household::current()->where('lot_id', $lotId)->select('id'))
                ->exists();
    }

    /**
     * The person's homes (not a stay, by Occupancy's one rule) that overlap the period.
     *
     * @return Builder<Occupancy>
     */
    private function homesIn(Period $period, int $personId): Builder
    {
        return Occupancy::current()->homes()->where('contact_id', $personId)
            ->where('moved_in', '<=', $period->end->toDateString())
            ->where(fn (Builder $q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $period->start->toDateString()));
    }

    /** @return array<int, true> the lots the person owned at some point in the period */
    private function lotsOwned(PeriodFacts $facts, int $personId): array
    {
        $owns = [];
        foreach ($facts->ownerships as $ownership) {
            /** @var OwnershipFact $ownership */
            if ($ownership->contactId === $personId && $this->overlaps($facts->period, $ownership->from, $ownership->to)) {
                $owns[$ownership->lotId] = true;
            }
        }

        return $owns;
    }

    /**
     * The households the person made their home in at some point in the period: not a stay, as Occupancy::isStay()
     * decides, so an "other" with an expected end is a stay too. Read from the register rather than the facts, which
     * do not carry the expected end; only households in the facts can be shown, so a withdrawn one adds nothing.
     *
     * @return array<int, true>
     */
    private function homes(PeriodFacts $facts, int $personId): array
    {
        $homes = [];
        foreach ($this->homesIn($facts->period, $personId)->pluck('household_id') as $householdId) {
            $homes[(int) $householdId] = true;
        }

        return $homes;
    }

    private function overlaps(Period $period, CarbonImmutable $from, ?CarbonImmutable $to): bool
    {
        return $from <= $period->end && ($to === null || $to >= $period->start);
    }

    private function person(PersonLine $line): PersonFigures
    {
        return new PersonFigures($line->personId, $line->name, $line->owed, $line->done, $this->left($line->owed, $line->done));
    }

    private function left(float $owed, float $done): float
    {
        return max(0.0, round($owed - $done, 2));
    }

    /** @param list<PersonFigures> $people */
    private function sum(array $people, string $field): float
    {
        return round(array_sum(array_map(fn (PersonFigures $p): float => $p->{$field}, $people)), 2);
    }
}
