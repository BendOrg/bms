<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use UnexpectedValueException;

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

        if ($days < Days::between($from, $to)) {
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
     * Days in the period on which nobody in a role that owes hours lives on the lot.
     */
    public function vacantDays(PeriodFacts $f, int $lotId): int
    {
        $period = $f->period;
        $lived = [];
        foreach ($f->stays as $stay) {
            if ($stay->lotId === $lotId && in_array($stay->role, $this->rules->rolesOwing, true)) {
                $lived[] = [$stay->from, $stay->to ?? $period->end];
            }
        }

        return $period->days() - Days::union(Days::clip($lived, $period->start, $period->end));
    }

    /**
     * Every lot's line for the period, in the order the lots are given.
     */
    public function overview(PeriodFacts $f): PeriodOverview
    {
        $spare = [];
        $lines = [];
        foreach ($f->lots as $lot) {
            $lines[] = $this->lotLine($f, $lot, $spare);
        }

        return new PeriodOverview($f->period, $lines);
    }

    /**
     * What a person owes overall for "My hours": their home lots plus the vacant-lot hours
     * for each lot they own personally while it is without residents.
     */
    public function myHours(PeriodFacts $f, int $personId): Owed
    {
        $owed = $this->owed($f, $personId);
        $hours = $owed->hours;
        $notes = $owed->notes;

        foreach ($f->lots as $lot) {
            $payer = $this->payer($f, $lot->id);
            if ($payer === null || $payer->organisationId !== null || $payer->personId !== $personId) {
                continue;
            }
            $vacant = $this->vacantDays($f, $lot->id);
            if ($vacant === 0) {
                continue;
            }
            $hours += $this->vacantHours($f, $vacant);
            $notes[] = 'owner of lot '.$lot->streetNo.($vacant < $f->period->days()
                ? ', without residents for '.$vacant.' days'
                : ', which has no residents');
        }

        return new Owed(round($hours, 2), $owed->days, $notes);
    }

    /**
     * The lines to check before invoicing: one per payer and lot, or one per person short
     * where each person is billed. Empty when billing is off.
     *
     * @return list<ShortfallLine>
     */
    public function shortfall(PeriodOverview $o): array
    {
        if (! $this->rules->billingOn) {
            return [];
        }
        $label = $o->period->label();
        $lines = [];
        foreach ($o->lots as $line) {
            if ($line->billTo === 'not billed') {
                continue;
            }
            $organisation = $line->kind === 'organisation';
            $rate = $organisation ? $this->orgRate() : $this->rules->ratePerHour;

            if ($line->billTo === 'each person') {
                foreach ($line->people as $person) {
                    if ($person->short > 0) {
                        $lines[] = new ShortfallLine($person->name, $line->lot->lotNo, $person->short,
                            round($person->short * $rate, 2), "work hours short, {$label}");
                    }
                }

                continue;
            }
            if ($line->amount <= 0) {
                continue;
            }
            if ($organisation && $this->rules->orgBilling === 'all_hours') {
                $hours = $this->orgHours($line->lot);
                $description = "all hours owed by {$line->lot->workHourHouseholds} households, {$label}";
            } else {
                $hours = $line->short;
                $description = "work hours short, {$label}";
            }
            $lines[] = new ShortfallLine($line->billTo, $line->lot->lotNo, $hours, $line->amount, $description);
        }

        return $lines;
    }

    /**
     * @param  array<int, float>  $spare  done hours per person not yet used, filled as owners are met
     */
    private function lotLine(PeriodFacts $f, LotFact $lot, array &$spare): LotLine
    {
        $r = $this->rules;
        $payer = $this->payer($f, $lot->id);
        $organisation = $payer !== null && $payer->organisationId !== null;
        $orgBilling = $organisation ? $this->orgBilling() : null;
        $orgPays = $orgBilling === 'all_hours';
        $notBilled = $orgBilling === 'none';
        $perPerson = $organisation ? $orgBilling === 'residents' : $this->billsEachPerson();
        $rate = $organisation ? $this->orgRate() : $r->ratePerHour;

        $people = [];
        $households = [];
        foreach ($this->residents($f, $lot->id) as $personId => $householdId) {
            $onLot = $this->owed($f, $personId, $lot->id);
            $notes = $onLot->notes;
            $done = 0.0;
            if ($onLot->hours > 0) {
                $overall = $this->owed($f, $personId)->hours;
                $share = 1.0;
                if ($overall > $onLot->hours) {
                    $share = $onLot->hours / $overall;
                    $notes[] = 'also owed hours in another lot this period';
                }
                $done = round(($f->hoursDone[$personId] ?? 0.0) * $share, 2);
            }
            $short = $orgPays || $notBilled ? 0.0 : round(max(0.0, $onLot->hours - $done), 2);
            $people[] = new PersonLine($personId, $this->name($f, $personId), $onLot->hours, $done, $short, $notes);
            $households[$householdId] = [
                ($households[$householdId][0] ?? 0.0) + $onLot->hours,
                ($households[$householdId][1] ?? 0.0) + $done,
            ];
        }

        if ($r->householdOffset && ! $orgPays && ! $notBilled) {
            $short = 0.0;
            foreach ($households as [$owed, $done]) {
                $short += max(0.0, $owed - $done);
            }
        } else {
            $short = array_sum(array_map(fn (PersonLine $p): float => $p->short, $people));
        }

        $kind = $organisation ? 'organisation' : 'residents';
        if (! $organisation && $payer !== null && $payer->personId !== null) {
            $vacant = $this->vacantDays($f, $lot->id);
            if ($vacant > 0) {
                $ownerId = $payer->personId;
                $owed = $this->vacantHours($f, $vacant);
                $spare[$ownerId] ??= max(0.0, ($f->hoursDone[$ownerId] ?? 0.0) - $this->owed($f, $ownerId)->hours);
                $done = round(min($spare[$ownerId], $owed), 2);
                $spare[$ownerId] -= $done;
                $ownerShort = round(max(0.0, $owed - $done), 2);
                $people[] = new PersonLine($ownerId, $f->people[$ownerId]->name ?? $payer->ownerName, $owed, $done, $ownerShort, [
                    $vacant === $f->period->days() ? 'owner of a vacant lot' : 'owner – lot without residents for '.$vacant.' days',
                ]);
                $short += $ownerShort;
                if ($vacant === $f->period->days()) {
                    $kind = 'vacant';
                }
            }
        }

        $owed = round(array_sum(array_map(fn (PersonLine $p): float => $p->owed, $people)), 2);
        $done = round(array_sum(array_map(fn (PersonLine $p): float => $p->done, $people)), 2);
        $short = round($short, 2);

        $notes = [];
        $amount = round($short * $rate, 2);
        $passOn = 0.0;
        if ($organisation) {
            $notes[] = match ($orgBilling) {
                'all_hours' => 'the organisation pays for all hours owed',
                'shortfall' => 'the organisation pays for hours not worked',
                'residents' => 'each resident is billed for their own shortfall',
                'none' => 'not billed',
            }.' (policy setting)';
            $passOnHours = min($done, $owed);
            if ($orgPays) {
                $orgHours = $this->orgHours($lot);
                $notes[] = $lot->workHourHouseholds.' households × '.$this->hours($r->hoursPerPeriod).' h = '
                    .$this->hours($orgHours).' h at $'.$this->hours($rate);
                $amount = round($orgHours * $rate, 2);
                $passOnHours = min($done, $orgHours);
            } elseif ($notBilled) {
                $amount = 0.0;
            }
            $passOn = match ($this->orgPassOn()) {
                'worked' => $notBilled ? 0.0 : round($passOnHours * $rate, 2),
                'received' => $amount,
                'none' => 0.0,
            };
        }
        if (! $r->billingOn) {
            $amount = 0.0;
            $passOn = 0.0;
        }
        $passOnTo = $passOn > 0 ? $r->orgPassOnTo : '';
        if ($passOn > 0) {
            $notes[] = 'pass on $'.number_format($passOn, 2).' to '.$passOnTo;
        }

        $billTo = match (true) {
            $notBilled => 'not billed',
            $perPerson => 'each person',
            $payer !== null => $payer->ownerName,
            default => 'no owner recorded',
        };
        $payerPersonId = $notBilled || $perPerson ? null : $payer?->personId;

        return new LotLine($lot, $kind, $billTo, $payerPersonId, $people, $owed, $done, $short, $amount, $passOn, $passOnTo, $notes);
    }

    /**
     * People who lived on the lot at some time in the period, with their household there.
     *
     * @return array<int, int> household id by person id
     */
    private function residents(PeriodFacts $f, int $lotId): array
    {
        $period = $f->period;
        $latest = [];
        foreach ($f->stays as $stay) {
            if ($stay->lotId !== $lotId || $stay->from > $period->end || ($stay->to !== null && $stay->to < $period->start)) {
                continue;
            }
            if (! isset($latest[$stay->personId]) || $stay->from >= $latest[$stay->personId]->from) {
                $latest[$stay->personId] = $stay;
            }
        }

        return array_map(fn ($stay): int => $stay->householdId, $latest);
    }

    /**
     * The owner billed for the lot: of those owning it on the last day of the period,
     * the one marked as receiving the invoice, else the longest-standing.
     */
    private function payer(PeriodFacts $f, int $lotId): ?OwnershipFact
    {
        $end = $f->period->end;
        $current = array_values(array_filter($f->ownerships, fn (OwnershipFact $o): bool => $o->lotId === $lotId
            && $o->from <= $end && ($o->to === null || $o->to >= $end)));
        if ($current === []) {
            return null;
        }
        foreach ($current as $owner) {
            if ($owner->receivesInvoice) {
                return $owner;
            }
        }
        usort($current, fn (OwnershipFact $a, OwnershipFact $b): int => $a->from <=> $b->from);

        return $current[0];
    }

    private function vacantHours(PeriodFacts $f, int $vacantDays): float
    {
        return round($this->rules->hoursPerVacantLotPeriod * $vacantDays / $f->period->days(), 2);
    }

    private function orgHours(LotFact $lot): float
    {
        return round($lot->workHourHouseholds * $this->rules->hoursPerPeriod, 2);
    }

    private function orgRate(): float
    {
        return $this->rules->orgRate ?? $this->rules->ratePerHour;
    }

    private function name(PeriodFacts $f, int $personId): string
    {
        return $f->people[$personId]->name ?? "Person {$personId}";
    }

    private function hours(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
    }

    private function billsEachPerson(): bool
    {
        return match ($this->rules->billTo) {
            'lot_owner' => false,
            'person' => true,
            default => throw new UnexpectedValueException("Unknown value '{$this->rules->billTo}' for the policy setting 'wh.bill_to'."),
        };
    }

    private function orgBilling(): string
    {
        $value = $this->rules->orgBilling;
        if (! in_array($value, ['all_hours', 'shortfall', 'residents', 'none'], true)) {
            throw new UnexpectedValueException("Unknown value '{$value}' for the policy setting 'wh.org_billing'.");
        }

        return $value;
    }

    private function orgPassOn(): string
    {
        $value = $this->rules->orgPassOn;
        if (! in_array($value, ['worked', 'received', 'none'], true)) {
            throw new UnexpectedValueException("Unknown value '{$value}' for the policy setting 'wh.org_passon'.");
        }

        return $value;
    }
}
