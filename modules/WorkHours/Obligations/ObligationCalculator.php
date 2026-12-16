<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\Facts\StayFact;
use UnexpectedValueException;

/**
 * Works out what each person owes from the rules and the facts of a period.
 */
final class ObligationCalculator
{
    public function __construct(private readonly WorkHoursRules $rules) {}

    /**
     * Hours a person owes in the period, on one lot when a lot is given.
     *
     * Exemptions do not add up: on each day the person owes, the highest share of the
     * exemptions covering that day counts, and the others count nothing that day (#198).
     * A standing half exemption with a full one for three months of a six-month period
     * leaves three months at half and three at nothing.
     */
    public function owed(PeriodFacts $f, int $personId, ?int $lotId = null): Owed
    {
        $period = $f->period;
        $notes = [];

        $from = $period->start;
        $to = $period->end;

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

        [$exemptDays, $exemptNotes] = $this->exemptDays($f, $personId, $owing, $days, $to);
        array_push($notes, ...$exemptNotes);

        if ($days < Days::between($from, $to)) {
            $notes[] = 'part of the period ('.$days.' days)';
        }

        $hours = round($this->rules->hoursPerPeriod * ($days - $exemptDays) / $period->days(), 2);

        return new Owed($hours, $days, $notes);
    }

    /**
     * Exempt days (each day weighted by the highest share covering it) within the owing days,
     * with a note for each exemption that counts on at least one day.
     *
     * @param  list<array{CarbonImmutable, CarbonImmutable}>  $owing  merged owing ranges
     * @return array{float, list<string>}
     */
    private function exemptDays(PeriodFacts $f, int $personId, array $owing, int $days, CarbonImmutable $periodEnd): array
    {
        $exemptions = [];
        $bounds = [];
        foreach ($f->exemptions as $exemption) {
            if ($exemption->personId !== $personId) {
                continue;
            }
            $from = $exemption->from->startOfDay();
            $to = ($exemption->to ?? $periodEnd)->startOfDay();
            if (Days::union(Days::clip($owing, $from, $to)) === 0) {
                continue;
            }
            $exemptions[] = [$exemption, $from, $to];
            $bounds[] = $from;
            $bounds[] = $to->addDay();
        }
        if ($exemptions === []) {
            return [0.0, []];
        }

        // Cut the time at every exemption's start and day after its end; within each piece the
        // same exemptions apply, and the highest share counts (the first given on a tie).
        usort($bounds, fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);
        $exemptDays = 0.0;
        $counted = [];
        for ($k = 0; $k < count($bounds) - 1; $k++) {
            $start = $bounds[$k];
            $end = $bounds[$k + 1]->subDay();
            $covered = Days::union(Days::clip($owing, $start, $end));
            if ($covered === 0) {
                continue;
            }
            $best = null;
            foreach ($exemptions as $n => [$exemption, $from, $to]) {
                if ($from <= $start && $to >= $end && ($best === null || $exemption->share > $exemptions[$best][0]->share)) {
                    $best = $n;
                }
            }
            if ($best === null) {
                continue;
            }
            $exemptDays += $exemptions[$best][0]->share * $covered;
            $counted[$best] = ($counted[$best] ?? 0) + $covered;
        }

        $notes = [];
        foreach ($exemptions as $n => [$exemption]) {
            if (! isset($counted[$n])) {
                continue;
            }
            $full = $exemption->share >= 1 && $counted[$n] === $days;
            $notes[] = ($full ? 'exempt' : 'partly exempt').' ('.$exemption->decisionRef.')';
        }

        return [min($exemptDays, (float) $days), $notes];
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

        return new PeriodOverview($f->period, $lines, $f->hoursDone);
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
            $owes = array_filter($this->vacantOwners($f, $lot->id), fn (OwnershipFact $o): bool => $o->contactId === $personId);
            if ($owes === []) {
                continue;
            }
            $vacant = $this->vacantDays($f, $lot->id);
            if ($vacant === 0) {
                continue;
            }
            $hours += $this->vacantHours($f, $vacant);
            $notes[] = 'owner of lot '.$lot->lotNo.($vacant < $f->period->days()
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

            if ($line->billTo === 'each household') {
                array_push($lines, ...$this->householdShortfall($line, $rate, $label));

                continue;
            }
            if ($line->billTo === 'each person') {
                foreach ($line->people as $person) {
                    if ($person->billed > 0) {
                        $lines[] = new ShortfallLine($person->name, $line->lot->lotNo, $person->billed,
                            round($person->billed * $rate, 2), "work hours short, {$label}");
                    }
                }

                continue;
            }
            if ($line->amount <= 0) {
                continue;
            }
            if ($organisation && $this->rules->orgBilling === 'all_hours') {
                $hours = $this->orgHours($line->lot);
                $description = "all hours owed by {$line->lot->households} households, {$label}";
            } else {
                $hours = $line->short;
                $description = "work hours short, {$label}".$this->whose($line);
            }
            $lines[] = new ShortfallLine($line->billTo, $line->lot->lotNo, $hours, $line->amount, $description, $line->payerCurrency ?? '');
        }

        return $lines;
    }

    /** The name a currency choice is shown under: Dollars, the alternative currency's name, or 'not recorded'. */
    private function currencyName(?string $currency, string $periodStart): string
    {
        return match ($currency) {
            null => 'not recorded',
            'dollars' => 'Dollars',
            'alternative' => $this->rules->altCurrencyName ?? throw MissingPolicySetting::for('wh.alt_currency_name', $periodStart),
            default => throw new UnexpectedValueException("Unknown currency '{$currency}' in an owner's currency choice."),
        };
    }

    /** How a person appears on the invoice: their name, or "vacant lot", naming the owner when several owe it. */
    private function billedName(LotLine $line, PersonLine $person): string
    {
        if (! $person->vacantOwner) {
            return $person->name;
        }
        $owners = count(array_filter($line->people, fn (PersonLine $p): bool => $p->vacantOwner));

        return $owners > 1 ? "vacant lot ({$person->name})" : 'vacant lot';
    }

    /** Whose hours a lot's payer is billed for, for the invoice: ": Alex Smith 4 h, vacant lot 12 h". */
    private function whose(LotLine $line): string
    {
        $parts = [];
        foreach ($line->people as $person) {
            if ($person->billed > 0) {
                $parts[] = $this->billedName($line, $person).' '.$this->hours($person->billed).' h';
            }
        }

        return $parts === [] ? '' : ': '.implode(', ', $parts);
    }

    /**
     * @param  array<int, float>  $spare  done hours per person not yet used, filled as owners are met
     */
    private function lotLine(PeriodFacts $f, LotFact $lot, array &$spare): LotLine
    {
        $payer = $this->payer($f, $lot->id);
        $organisation = $payer !== null && $payer->isOrganisation;
        $orgBilling = $organisation ? $this->orgBilling() : null;
        $notBilled = $orgBilling === 'none';
        $perPerson = $organisation ? $orgBilling === 'residents' : $this->billing() === 'person';
        $perHousehold = ! $organisation && $this->billing() === 'household';

        $people = $this->residentLines($f, $lot);

        $kind = $organisation ? 'organisation' : 'residents';
        if (! $organisation && $payer !== null) {
            $vacant = $this->vacantDays($f, $lot->id);
            if ($vacant > 0) {
                foreach ($this->vacantOwners($f, $lot->id) as $owner) {
                    $people[] = $this->vacantOwnerLine($f, $owner, $vacant, $spare);
                }
                if ($vacant === $f->period->days()) {
                    $kind = 'vacant';
                }
            }
        }

        $owed = round(array_sum(array_map(fn (PersonLine $p): float => $p->owed, $people)), 2);
        $done = round(array_sum(array_map(fn (PersonLine $p): float => $p->done, $people)), 2);
        $short = round(array_sum(array_map(fn (PersonLine $p): float => $p->billed, $people)), 2);

        [$amount, $passOn, $notes] = $organisation
            ? $this->organisationCharge($lot, $orgBilling, $owed, $done, $short)
            : [round($short * $this->rules->ratePerHour, 2), 0.0, []];
        if (! $this->rules->billingOn) {
            $amount = 0.0;
            $passOn = 0.0;
        }
        $passOnTo = $passOn > 0 ? $this->rules->orgPassOnTo : '';
        if ($passOn > 0) {
            $notes[] = 'pass on $'.number_format($passOn, 2).' to '.$passOnTo;
        }

        $billTo = match (true) {
            $notBilled => 'not billed',
            $perPerson => 'each person',
            $perHousehold => 'each household',
            $payer !== null => $payer->ownerName,
            default => 'no owner recorded',
        };
        $payerPersonId = $notBilled || $perPerson || $perHousehold || $organisation ? null : $payer?->contactId;
        $householdPayers = $perHousehold ? $this->householdPayers($f, $lot, $people, $payer) : [];
        // The owner's currency matters wherever an owner gets a bill: the whole lot's, or the empty-lot hours under household billing.
        $payerCurrency = $notBilled || $perPerson || $payer === null ? null : $this->currencyName($payer->currency, $f->period->start->toDateString());

        return new LotLine($lot, $kind, $billTo, $payerPersonId, $people, $owed, $done, $short, $amount, $passOn, $passOnTo, $notes,
            $householdPayers, $payerCurrency);
    }

    /**
     * A line for each person who lived on the lot in the period.
     *
     * @return list<PersonLine>
     */
    private function residentLines(PeriodFacts $f, LotFact $lot): array
    {
        return array_map(fn (array $row): PersonLine => new PersonLine(
            $row['id'], $this->name($f, $row['id']), $row['owed'], $row['done'], $row['short'], $row['notes'], $row['billed'],
            householdId: $row['household'],
        ), $this->residentRows($f, $lot));
    }

    /**
     * Nobody on the lot is short when an organisation owns it and pays for all hours or is not billed.
     */
    private function nobodyShort(PeriodFacts $f, LotFact $lot): bool
    {
        $payer = $this->payer($f, $lot->id);
        if ($payer === null || ! $payer->isOrganisation) {
            return false;
        }

        return in_array($this->orgBilling(), ['all_hours', 'none'], true);
    }

    /**
     * Each resident's owed, done, short and billed hours on the lot. With the household offset,
     * each household's short is shared among its members who are short themselves, in
     * proportion to their own short, the rounding remainder going to the last. The hours that
     * covered a housemate ('lent') come from the members with hours to spare, in proportion to
     * their spare hours, so the same hours are not spent again on a vacant lot (#197).
     *
     * @return list<array{id: int, household: int, owed: float, done: float, short: float, notes: list<string>, billed: float, lent: float}>
     */
    private function residentRows(PeriodFacts $f, LotFact $lot): array
    {
        $nobodyShort = $this->nobodyShort($f, $lot);
        $rows = [];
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
            $short = $nobodyShort ? 0.0 : round(max(0.0, $onLot->hours - $done), 2);
            $rows[] = ['id' => $personId, 'household' => $householdId, 'owed' => $onLot->hours, 'done' => $done, 'short' => $short, 'notes' => $notes, 'billed' => $short, 'lent' => 0.0];
        }

        if ($this->rules->householdOffset && ! $nobodyShort) {
            $households = [];
            foreach ($rows as $i => $row) {
                $households[$row['household']][] = $i;
            }
            foreach ($households as $members) {
                $owed = array_sum(array_map(fn (int $i): float => $rows[$i]['owed'], $members));
                $done = array_sum(array_map(fn (int $i): float => $rows[$i]['done'], $members));
                $householdShort = round(max(0.0, $owed - $done), 2);
                $short = array_values(array_filter($members, fn (int $i): bool => $rows[$i]['short'] > 0));
                $ownShort = array_sum(array_map(fn (int $i): float => $rows[$i]['short'], $short));
                $left = $householdShort;
                foreach ($members as $i) {
                    $rows[$i]['billed'] = 0.0;
                }
                foreach ($short as $n => $i) {
                    $part = $n === count($short) - 1 ? round($left, 2) : round($householdShort * $rows[$i]['short'] / $ownShort, 2);
                    $rows[$i]['billed'] = $part;
                    $left -= $part;
                }

                // Hours that covered a housemate's short, taken from those with hours to spare.
                $covered = round($ownShort - $householdShort, 2);
                $spare = array_map(fn (int $i): float => max(0.0, $rows[$i]['done'] - $rows[$i]['owed']), $members);
                $totalSpare = array_sum($spare);
                if ($covered > 0 && $totalSpare > 0) {
                    foreach ($members as $n => $i) {
                        $rows[$i]['lent'] = round($covered * $spare[$n] / $totalSpare, 2);
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * Hours of a person's that the household offset used to cover housemates on their home lots.
     */
    private function lentToHousemates(PeriodFacts $f, int $personId): float
    {
        if (! $this->rules->householdOffset) {
            return 0.0;
        }
        $lent = 0.0;
        foreach ($f->lots as $lot) {
            if (! array_key_exists($personId, $this->residents($f, $lot->id))) {
                continue;
            }
            foreach ($this->residentRows($f, $lot) as $row) {
                if ($row['id'] === $personId) {
                    $lent += $row['lent'];
                }
            }
        }

        return $lent;
    }

    /**
     * The personal owner's line for the days the lot is without residents. Their done hours
     * count here only as far as they are not needed on their home lots: not for their own
     * hours there, nor, with the household offset, for a housemate's (#197). Each person has
     * one pool of spare hours.
     *
     * @param  array<int, float>  $spare
     */
    private function vacantOwnerLine(PeriodFacts $f, OwnershipFact $owner, int $vacant, array &$spare): PersonLine
    {
        $ownerId = $owner->contactId;
        $owed = $this->vacantHours($f, $vacant);
        $spare[$ownerId] ??= max(0.0, ($f->hoursDone[$ownerId] ?? 0.0) - $this->owed($f, $ownerId)->hours - $this->lentToHousemates($f, $ownerId));
        $done = round(min($spare[$ownerId], $owed), 2);
        $spare[$ownerId] -= $done;
        $short = round(max(0.0, $owed - $done), 2);

        return new PersonLine($ownerId, $f->people[$ownerId]->name ?? $owner->ownerName, $owed, $done, $short, [
            $vacant === $f->period->days() ? 'owner of a vacant lot' : 'owner – lot without residents for '.$vacant.' days',
        ], $short, vacantOwner: true);
    }

    /**
     * The amount, pass-on and notes for a lot owned by an organisation.
     *
     * @return array{float, float, list<string>}
     */
    private function organisationCharge(LotFact $lot, string $orgBilling, float $owed, float $done, float $short): array
    {
        $rate = $this->orgRate();
        $notes = [match ($orgBilling) {
            'all_hours' => 'the organisation pays for all hours owed',
            'shortfall' => 'the organisation pays for hours not worked',
            'residents' => 'each resident is billed for their own shortfall',
            'none' => 'not billed',
        }.' (policy setting)'];

        $amount = $orgBilling === 'none' ? 0.0 : round($short * $rate, 2);
        $passOnHours = min($done, $owed);
        if ($orgBilling === 'all_hours') {
            $orgHours = $this->orgHours($lot);
            $notes[] = $lot->households.' households × '.$this->hours($this->rules->hoursPerPeriod).' h = '
                .$this->hours($orgHours).' h at $'.$this->hours($rate);
            $amount = round($orgHours * $rate, 2);
            $passOnHours = min($done, $orgHours);
        }
        $passOn = match ($this->orgPassOn()) {
            'worked' => $orgBilling === 'none' ? 0.0 : round($passOnHours * $rate, 2),
            'received' => $amount,
            'none' => 0.0,
        };

        return [$amount, $passOn, $notes];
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
    /**
     * The lot's owners at the end of the period, oldest first.
     *
     * @return list<OwnershipFact>
     */
    private function currentOwners(PeriodFacts $f, int $lotId): array
    {
        $end = $f->period->end;
        $current = array_values(array_filter($f->ownerships, fn (OwnershipFact $o): bool => $o->lotId === $lotId
            && $o->from <= $end && ($o->to === null || $o->to >= $end)));
        usort($current, fn (OwnershipFact $a, OwnershipFact $b): int => $a->from <=> $b->from);

        return $current;
    }

    private function payer(PeriodFacts $f, int $lotId): ?OwnershipFact
    {
        $current = $this->currentOwners($f, $lotId);
        if ($current === []) {
            return null;
        }
        foreach ($current as $owner) {
            if ($owner->receivesInvoice) {
                return $owner;
            }
        }

        return $current[0];
    }

    /**
     * The owners who owe the vacant-lot hours (#72): the owner who receives the invoice, or every
     * current owner, as wh.vacant_lot_owners_owing says. None for a lot an organisation owns, which
     * wh.org_billing decides instead.
     *
     * @return list<OwnershipFact>
     */
    private function vacantOwners(PeriodFacts $f, int $lotId): array
    {
        $payer = $this->payer($f, $lotId);
        if ($payer === null || $payer->isOrganisation) {
            return [];
        }

        return match ($this->rules->vacantLotOwnersOwing) {
            'one' => [$payer],
            'each' => array_values(array_filter($this->currentOwners($f, $lotId), fn (OwnershipFact $o): bool => ! $o->isOrganisation)),
            default => throw new UnexpectedValueException("Unknown value '{$this->rules->vacantLotOwnersOwing}' for the policy setting 'wh.vacant_lot_owners_owing'."),
        };
    }

    private function vacantHours(PeriodFacts $f, int $vacantDays): float
    {
        return round($this->rules->hoursPerVacantLotPeriod * $vacantDays / $f->period->days(), 2);
    }

    private function orgHours(LotFact $lot): float
    {
        return round($lot->households * $this->rules->hoursPerPeriod, 2);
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

    /** Who the bill for unworked hours goes to: the lot owner, each person, or each household's bill recipient. */
    private function billing(): string
    {
        if (! in_array($this->rules->billTo, ['lot_owner', 'person', 'household'], true)) {
            throw new UnexpectedValueException("Unknown value '{$this->rules->billTo}' for the policy setting 'wh.bill_to'.");
        }

        return $this->rules->billTo;
    }

    /**
     * Who receives each household's bill (#72): the resident ticked "receives household bills", else the
     * household's longest-standing resident in the period. A vacant-lot owner line goes to the lot's payer,
     * under household id 0.
     *
     * @param  list<PersonLine>  $people
     * @return array<int, string>
     */
    private function householdPayers(PeriodFacts $f, LotFact $lot, array $people, ?OwnershipFact $payer): array
    {
        $period = $f->period;
        $stays = array_values(array_filter($f->stays, fn (StayFact $s): bool => $s->lotId === $lot->id
            && $s->from <= $period->end && ($s->to === null || $s->to >= $period->start)));
        usort($stays, fn (StayFact $a, StayFact $b): int => [$a->from, $a->personId] <=> [$b->from, $b->personId]);

        $payers = [];
        foreach ($people as $person) {
            if ($person->vacantOwner) {
                $payers[0] = $payer?->ownerName ?? 'no owner recorded';

                continue;
            }
            $household = (int) $person->householdId;
            if (isset($payers[$household])) {
                continue;
            }
            $inHousehold = array_values(array_filter($stays, fn (StayFact $s): bool => $s->householdId === $household));
            // The ticked resident who stayed latest: someone who left keeps no claim on the bill.
            $ticked = array_values(array_filter($inHousehold, fn (StayFact $s): bool => $s->receivesBills));
            usort($ticked, fn (StayFact $a, StayFact $b): int => [$b->to === null, $b->to, $b->from] <=> [$a->to === null, $a->to, $a->from]);
            $chosen = $ticked[0] ?? $inHousehold[0] ?? null;
            $payers[$household] = $chosen === null ? $person->name : $this->name($f, $chosen->personId);
        }

        return $payers;
    }

    /**
     * One bill line per household that is short, to whoever receives its bills.
     *
     * @return list<ShortfallLine>
     */
    private function householdShortfall(LotLine $line, float $rate, string $label): array
    {
        $groups = [];
        foreach ($line->people as $person) {
            if ($person->billed > 0) {
                $groups[$person->vacantOwner ? 0 : (int) $person->householdId][] = $person;
            }
        }

        $lines = [];
        foreach ($groups as $household => $members) {
            $hours = round(array_sum(array_map(fn (PersonLine $p): float => $p->billed, $members)), 2);
            $whose = implode(', ', array_map(fn (PersonLine $p): string => $this->billedName($line, $p).' '.$this->hours($p->billed).' h', $members));
            $lines[] = new ShortfallLine($line->householdPayers[$household] ?? 'no one recorded', $line->lot->lotNo, $hours,
                round($hours * $rate, 2), "work hours short, {$label}: {$whose}", $household === 0 ? ($line->payerCurrency ?? '') : '');
        }

        return $lines;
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
