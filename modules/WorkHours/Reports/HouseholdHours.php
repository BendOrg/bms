<?php

namespace Modules\WorkHours\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\Facts\StayFact;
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
        // A leaving user sees only their own hours.
        if ($viewer->isLeavingUser()) {
            return [];
        }

        $rules = WorkHoursRules::forPeriod($period, $this->settings);
        $facts = $this->reader->read($period, $this->calendar);
        $overview = (new ObligationCalculator($rules))->overview($facts);

        // With $ownOnly (My hours) a reader of the reports gets nothing extra: only their own lots and homes.
        $readsAll = ! $ownOnly && Gate::forUser($viewer)->allows('view-wh-reports');
        $owns = $this->lotsOwned($facts, $viewer->id);
        $homes = $this->homes($facts, $viewer->id);

        $shown = [];
        foreach ($overview->lots as $line) {
            $lot = $line->lot;
            if ($lotId !== null && $lot->id !== $lotId) {
                continue;
            }
            $owner = $readsAll || isset($owns[$lot->id]);

            $households = [];
            $vacant = [];
            foreach ($line->people as $person) {
                if ($person->vacantOwner) {
                    $vacant[] = $person;
                } else {
                    $households[(int) $person->householdId][] = $person;
                }
            }

            $lotFigures = [];
            foreach ($households as $householdId => $members) {
                $lives = $readsAll || isset($homes[$householdId]);
                if ($owner || $lives) {
                    $lotFigures[] = [$householdId, $members, $lives];
                }
            }
            $shown[] = [$lot, $lotFigures, $owner ? $vacant : []];
        }

        $householdIds = array_merge(...array_map(fn (array $lot): array => array_column($lot[1], 0), $shown));
        $labels = $householdIds === [] ? [] : Household::query()->whereIn('id', $householdIds)->pluck('label', 'id')->all();

        $figures = [];
        foreach ($shown as [$lot, $lotFigures, $vacant]) {
            usort($lotFigures, fn (array $a, array $b): int => strnatcmp((string) ($labels[$a[0]] ?? ''), (string) ($labels[$b[0]] ?? '')) ?: $a[0] <=> $b[0]);
            foreach ($lotFigures as [$householdId, $members, $lives]) {
                $people = array_map($this->person(...), $members);
                $owed = $this->sum($people, 'owed');
                $done = $this->sum($people, 'done');
                // Where a household shares its hours, one person's spare hours cover another's.
                $left = $rules->householdOffset ? $this->left($owed, $done) : $this->sum($people, 'left');
                // A line with nothing owed and nothing done (a visitor, say) adds nothing, so it is not listed.
                // The household itself still shows, even when no line is left.
                $listed = array_values(array_filter($people, fn (PersonFigures $p): bool => $p->owed != 0.0 || $p->done != 0.0));
                $figures[] = new HouseholdFigures($householdId, (string) ($labels[$householdId] ?? ''), $lot->id, $lot->lotNo,
                    $owed, $done, $left, $lives ? $listed : null);
            }
            if ($vacant !== []) {
                $shares = array_map($this->person(...), $vacant);
                $figures[] = new HouseholdFigures(null, self::VACANT_LABEL, $lot->id, $lot->lotNo,
                    $this->sum($shares, 'owed'), $this->sum($shares, 'done'), $this->sum($shares, 'left'), null);
            }
        }

        return $figures;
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

    /** @return array<int, true> the households the person made their home in at some point in the period (not a visit or a house-sit) */
    private function homes(PeriodFacts $facts, int $personId): array
    {
        $homes = [];
        foreach ($facts->stays as $stay) {
            /** @var StayFact $stay */
            if ($stay->personId === $personId && ! in_array($stay->role, Occupancy::TEMPORARY, true)
                && $this->overlaps($facts->period, $stay->from, $stay->to)) {
                $homes[$stay->householdId] = true;
            }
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
