<?php

namespace Modules\WorkHours\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Values\Hours;
use Modules\Register\Api\RegisterReader;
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
 * vacant lot share; someone whose home is in a household also sees its people; someone with view-wh-lot-hours
 * sees both everywhere. That is apart from view-wh-reports, which every resident may hold: the GM reports name
 * nobody (#466). "Left" is the hours not yet worked, owed less done and never below zero; it is not what is billed.
 */
class HouseholdHours
{
    public const VACANT_LABEL = 'Vacant lot share';

    public function __construct(
        private readonly PeriodCalendar $calendar,
        private readonly PeriodFactsReader $reader,
        private readonly PolicySettings $settings,
        private readonly RegisterReader $register,
    ) {}

    /** @return list<HouseholdFigures> in lot order, each lot's households by label, its vacant share last */
    public function for(Period $period, Contact $viewer, ?int $lotId = null, bool $ownOnly = false): array
    {
        // A leaving user sees only their own hours; on one lot, a viewer with no tie to it who may not
        // see every household's hours sees nothing. Either way there is nothing to read.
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

        // With $ownOnly (My hours) someone who sees every household's hours gets nothing extra: only their own lots and homes.
        $readsAll = ! $ownOnly && Gate::forUser($viewer)->allows('view-wh-lot-hours');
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
        $labels = $this->register->householdLabels($householdIds);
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
     * Whether the viewer could see any figure on the lot in the period: someone who sees every household's hours
     * (unless own only), an owner of the lot in the period, or someone whose home was in one of its households. Read the way the
     * period's facts are read, so a viewer this turns away would have got nothing anyway.
     */
    private function mayShowLot(Period $period, Contact $viewer, int $lotId, bool $ownOnly): bool
    {
        if (! $ownOnly && Gate::forUser($viewer)->allows('view-wh-lot-hours')) {
            return true;
        }
        if ($this->register->ownershipsBetween($period->start, $period->end, [$lotId], $viewer->id) !== []) {
            return true;
        }
        $lotHouseholds = $this->register->households([$lotId]);
        foreach ($this->register->homesBetween($viewer->id, $period->start, $period->end) as $home) {
            if (isset($lotHouseholds[$home->householdId])) {
                return true;
            }
        }

        return false;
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
     * The households the person made their home in at some point in the period: not a stay, as the register
     * decides, so an "other" with an expected end is a stay too. Read from the register rather than the facts, which
     * do not carry the expected end; only households in the facts can be shown, so a withdrawn one adds nothing.
     *
     * @return array<int, true>
     */
    private function homes(PeriodFacts $facts, int $personId): array
    {
        $homes = [];
        foreach ($this->register->homesBetween($personId, $facts->period->start, $facts->period->end) as $home) {
            $homes[$home->householdId] = true;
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
        return Hours::fromFloat($owed)->minus(Hours::fromFloat($done))->atLeastZero()->toFloat();
    }

    /** @param list<PersonFigures> $people */
    private function sum(array $people, string $field): float
    {
        return Hours::sum(array_map(fn (PersonFigures $p): Hours => Hours::fromFloat($p->{$field}), $people))->toFloat();
    }
}
