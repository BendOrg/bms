<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;

/**
 * Works out what each person owes from the rules and the facts of a period.
 */
final class ObligationCalculator
{
    public function __construct(private readonly WorkHoursRules $rules) {}

    /**
     * Hours a person owes in the period, on one lot when a lot is given.
     */
    public function owed(PeriodFacts $f, int $personId, ?int $lotId = null): Owed
    {
        $period = $f->period;
        $notes = [];

        $window = $this->window($f, $personId, $notes);
        if ($window === null) {
            return new Owed(0.0, 0, $notes);
        }
        [$from, $to] = $window;

        $owing = [];
        $otherRoles = false;
        foreach ($f->stays as $stay) {
            if ($stay->personId !== $personId || ($lotId !== null && $stay->lotId !== $lotId)) {
                continue;
            }
            $range = [$stay->from, $stay->to ?? $to];
            if (in_array($stay->role, $this->rules->rolesOwing, true)) {
                $owing[] = $range;
            } elseif (Days::clip([$range], $from, $to) !== []) {
                $otherRoles = true;
            }
        }
        $owing = Days::merge(Days::clip($owing, $from, $to));
        $days = Days::union($owing);

        if ($days === 0) {
            if ($otherRoles) {
                $notes[] = 'staying temporarily (visitor or house-sitter) – no hours owed here';
            }

            return new Owed(0.0, 0, $notes);
        }

        $exemptDays = 0.0;
        foreach ($f->exemptions as $exemption) {
            if ($exemption->personId !== $personId) {
                continue;
            }
            $covered = Days::union(Days::clip($owing, $exemption->from, $exemption->to ?? $to));
            if ($covered === 0) {
                continue;
            }
            $exemptDays += $exemption->share * $covered;
            $full = $exemption->share >= 1 && $covered === $days;
            $notes[] = ($full ? 'exempt' : 'partly exempt').' ('.$exemption->decisionRef.')';
        }
        $exemptDays = min($exemptDays, (float) $days);

        if ($days < $period->days() && ! $this->hasTurnsNote($notes)) {
            $notes[] = 'part of the period ('.$days.' days)';
        }

        $hours = round($this->rules->hoursPerPeriod * ($days - $exemptDays) / $period->days(), 2);

        return new Owed($hours, $days, $notes);
    }

    /**
     * The days in the period the person is of an age to owe hours, or null when none.
     *
     * @param  list<string>  $notes
     * @return array{CarbonImmutable, CarbonImmutable}|null
     */
    private function window(PeriodFacts $f, int $personId, array &$notes): ?array
    {
        $period = $f->period;
        $from = $period->start;
        $to = $period->end;

        $birthDate = $f->people[$personId]->birthDate ?? null;
        if ($birthDate === null) {
            $notes[] = 'birthdate missing – counted as an adult';

            return [$from, $to];
        }

        $adultAge = $this->rules->adultAge;
        $adultOn = $birthDate->addYears($adultAge)->startOfDay();
        if ($adultOn > $period->end) {
            $notes[] = "under {$adultAge} (listed under their carer)";

            return null;
        }
        if ($adultOn > $period->start) {
            $from = $adultOn;
            $notes[] = "turns {$adultAge} on ".$adultOn->format('j M Y');
        }

        $upperAge = $this->rules->exemptFromAge;
        if ($upperAge !== null) {
            $upperOn = $birthDate->addYears($upperAge)->startOfDay();
            if ($upperOn <= $period->start) {
                $notes[] = "{$upperAge} or over";

                return null;
            }
            if ($upperOn <= $period->end) {
                $to = $upperOn->subDay();
                $notes[] = "turns {$upperAge} on ".$upperOn->format('j M Y');
            }
        }

        return $from <= $to ? [$from, $to] : null;
    }

    /**
     * @param  list<string>  $notes
     */
    private function hasTurnsNote(array $notes): bool
    {
        foreach ($notes as $note) {
            if (str_starts_with($note, 'turns ')) {
                return true;
            }
        }

        return false;
    }
}
