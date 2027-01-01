<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\Facts\StayFact;
use UnexpectedValueException;

/**
 * Works out what each person owes from the rules and the facts of a period.
 *
 * The calculation works in Hours (whole hundredths) and Money (whole cents), so sums are exact; a share
 * of hours and a price at a rate are each rounded once, to the hundredth or the cent (#206). The lines
 * it returns carry plain numbers for the pages, converted at the end.
 *
 * It says why with Note values and the bill-to mode with BillMode; ObligationWords writes the words (#205).
 * The rules are parsed once, when they are read (WorkHoursRules), and the values derived from them are
 * fixed here, in the constructor, so the calculation never looks a setting up half way through.
 */
final class ObligationCalculator
{
    /** The rate an organisation is billed at: wh.org_rate, or the normal rate when it is left empty. */
    private readonly Money $orgRate;

    public function __construct(private readonly WorkHoursRules $rules)
    {
        $this->orgRate = $rules->orgRate ?? $rules->ratePerHour;
    }

    /**
     * Hours a person owes in the period, on one lot when a lot is given.
     *
     * Exemptions do not add up: on each day the person owes, the highest share of the
     * exemptions covering that day counts, and the others count nothing that day (#198).
     * A standing half exemption with a full one for three months of a six-month period
     * leaves three months at half and three at nothing.
     *
     * The hours are wh.hours_per_period × (owing days − exempt days) ÷ days in the period, where
     * exempt days are weighted by their share, rounded once, at the end, to the hundredth. Sums of
     * these figures (a lot, a household, My hours) are exact.
     */
    public function owed(PeriodFacts $f, int $personId, ?int $lotId = null): Owed
    {
        [$hours, $days, $notes] = $this->owe($f, $personId, $lotId);

        return new Owed($hours->toFloat(), $days, $notes);
    }

    /**
     * The figures of owed(), the hours as Hours.
     *
     * A mover's hours on each lot are rounded on their own, so the lots could differ from their
     * total by a hundredth; one lot takes the difference (settle(): the lot of their latest stay,
     * unless that would show nothing or less), and the lots add up to the total exactly (#288, #329).
     *
     * @return array{Hours, int, list<Note>}
     */
    private function owe(PeriodFacts $f, int $personId, ?int $lotId = null): array
    {
        [$units, $days, $notes] = $this->owing($f, $personId, $lotId);
        if ($lotId === null && $days > 0) {
            // Someone living on two lots at once owes on each, so the lots add up to more than the days (#446).
            $onLots = $this->unitsOnLots($f, $personId);
            if ($onLots > $units) {
                $units = $onLots;
                $notes[] = Note::livesOnSeveralLots();
            }
        }
        $hours = $this->unitsToHours($f, $units);

        if ($lotId !== null && $days > 0) {
            $lots = $this->owingLots($f, $personId);
            if (count($lots) > 1 && array_key_exists($lotId, $lots)) {
                $all = 0;
                $parts = [];
                foreach (array_keys($lots) as $lot) {
                    $lotUnits = $lot === $lotId ? $units : $this->owing($f, $personId, $lot)[0];
                    $all += $lotUnits;
                    $parts[$lot] = $this->unitsToHours($f, $lotUnits);
                }
                $hours = $this->settle($parts, $this->unitsToHours($f, $all))[$lotId];
            }
        }

        return [$hours, $days, $notes];
    }

    /** What a person owes on each of their lots, added up, in hundredths of a day. */
    private function unitsOnLots(PeriodFacts $f, int $personId): int
    {
        return array_sum(array_map(fn (int $lot): int => $this->owing($f, $personId, $lot)[0], array_keys($this->owingLots($f, $personId))));
    }

    /**
     * Parts of a mover's figure, one per lot in the order of owingLots(), each rounded on its own,
     * with the difference from the total (a hundredth or so) put on one of them, so they add up
     * to the total exactly (#288).
     *
     * The lot of the latest stay takes it (#288, ruled 17 Dec 2026), unless its part is nothing
     * (a full exemption there) or would go below zero; then the next-latest lot whose part is above
     * nothing and stays at zero or above takes it, and failing that the largest part (#329). No lot
     * shows a negative figure.
     *
     * @param  array<int, Hours>  $parts  lot id => part, the lot of the latest stay last
     * @return array<int, Hours>
     */
    private function settle(array $parts, Hours $total): array
    {
        $difference = $total->minus(Hours::sum($parts));
        if ($difference->isZero()) {
            return $parts;
        }
        $taker = null;
        foreach (array_reverse(array_keys($parts), true) as $lot) {
            $settled = $parts[$lot]->plus($difference);
            if ($parts[$lot]->isPositive() && ($settled->isPositive() || $settled->isZero())) {
                $taker = $lot;
                break;
            }
        }
        if ($taker === null) {
            foreach (array_reverse(array_keys($parts)) as $lot) {
                if ($taker === null || $parts[$lot]->greaterThan($parts[$taker])) {
                    $taker = $lot;
                }
            }
        }
        $parts[$taker] = $parts[$taker]->plus($difference);

        return $parts;
    }

    /** Owing days less exempt days, in hundredths of a day, as hours of the period (rounded once). */
    private function unitsToHours(PeriodFacts $f, int $units): Hours
    {
        return $this->rules->hoursPerPeriod->share($units, $f->period->days() * 100);
    }

    /**
     * The lots on which a person owes hours in the period, ordered by the start of their latest
     * owing stay on each, so the lot of their latest stay comes last.
     *
     * @return array<int, CarbonImmutable> lot id => start of the latest owing stay there
     */
    private function owingLots(PeriodFacts $f, int $personId): array
    {
        $period = $f->period;
        $lots = [];
        foreach ($f->stays as $stay) {
            if ($stay->personId !== $personId || ! in_array($stay->role, $this->rules->rolesOwing, true)
                || Days::clip([[$stay->from, $stay->to ?? $period->end]], $period->start, $period->end) === []) {
                continue;
            }
            if (! isset($lots[$stay->lotId]) || $stay->from >= $lots[$stay->lotId]) {
                $lots[$stay->lotId] = $stay->from;
            }
        }
        // Stable, so on a tie the lot met last stays last, as lastLot() takes it.
        uasort($lots, fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);

        return $lots;
    }

    /**
     * Owing days less exempt days in hundredths of a day, the owing days and the notes of
     * a person in the period, on one lot when a lot is given.
     *
     * @return array{int, int, list<Note>}
     */
    private function owing(PeriodFacts $f, int $personId, ?int $lotId = null): array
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
                $notes[] = Note::notOwingRole();
            }

            return [0, 0, $notes];
        }

        [$exemptDays, $exemptNotes] = $this->exemptDays($f, $personId, $owing, $days, $to);
        array_push($notes, ...$exemptNotes);

        if ($days < Days::between($from, $to)) {
            $notes[] = Note::partOfPeriod($days);
        }

        // In hundredths of a day, as an exemption's share is in hundredths.
        return [$days * 100 - $exemptDays, $days, $notes];
    }

    /**
     * Exempt days in hundredths of a day (each day weighted by the highest share covering it)
     * within the owing days, with a note for each exemption that counts on at least one day.
     *
     * @param  list<array{CarbonImmutable, CarbonImmutable}>  $owing  merged owing ranges
     * @return array{int, list<Note>}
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
            return [0, []];
        }

        // Cut the time at every exemption's start and day after its end; within each piece the
        // same exemptions apply, and the highest share counts (the first given on a tie).
        usort($bounds, fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);
        $exemptDays = 0;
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
            // A share is stored with two decimals (DECIMAL(3,2)).
            $exemptDays += (int) round($exemptions[$best][0]->share * 100) * $covered;
            $counted[$best] = ($counted[$best] ?? 0) + $covered;
        }

        $notes = [];
        foreach ($exemptions as $n => [$exemption]) {
            if (! isset($counted[$n])) {
                continue;
            }
            $notes[] = Note::exempt($exemption->decisionRef, $exemption->share >= 1 && $counted[$n] === $days);
        }

        return [min($exemptDays, $days * 100), $notes];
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
     * For each household of the lot that someone lived in during the period, the days on which at least
     * one person in a role that owes hours lived there, as vacantDays() counts them; overlapping stays
     * count a day once. An organisation billed all hours pays for a household by these days, and a
     * household nobody lived in costs nothing (ruling of 17 Dec 2026, #202).
     *
     * @return array<int, int> days by household id, most days first (then by household id)
     */
    public function householdDaysLived(PeriodFacts $f, int $lotId): array
    {
        $period = $f->period;
        $lived = [];
        foreach ($f->stays as $stay) {
            if ($stay->lotId === $lotId && in_array($stay->role, $this->rules->rolesOwing, true)) {
                $lived[$stay->householdId][] = [$stay->from, $stay->to ?? $period->end];
            }
        }
        $days = [];
        foreach ($lived as $householdId => $ranges) {
            $n = Days::union(Days::clip($ranges, $period->start, $period->end));
            if ($n > 0) {
                $days[$householdId] = $n;
            }
        }
        uksort($days, fn (int $a, int $b): int => [$days[$b], $a] <=> [$days[$a], $b]);

        return $days;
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
        if ($this->rules->orgBilling === OrgBilling::Shortfall && $f->pooling !== []) {
            $lines = $this->pool($f, $lines);
        }
        if ($this->rules->orgBilling === OrgBilling::AllHours && $this->rules->orgPassOn === OrgPassOn::Worked && $this->rules->billingOn && $f->pooling !== []) {
            $lines = $this->shareWork($f, $lines);
        }

        return new PeriodOverview($f->period, $lines, $f->hoursDone);
    }

    /**
     * What a person owes overall for "My hours": their home lots plus the vacant-lot hours
     * for each lot they own personally while it is without residents.
     */
    public function myHours(PeriodFacts $f, int $personId): Owed
    {
        [$hours, $days, $notes] = $this->owe($f, $personId);

        foreach ($f->lots as $lot) {
            $vacant = $this->vacantDaysOwed($f, $personId, $lot->id);
            if ($vacant === 0) {
                continue;
            }
            $hours = $hours->plus($this->vacantHours($f, $vacant));
            $notes[] = Note::ownsLotWithoutResidents($lot->lotNo, $vacant, $f->period->days());
        }

        return new Owed($hours->toFloat(), $days, $notes);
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
            // An owner who sold during the period is billed apart for their vacant days (#209).
            $people = [];
            $formerAmount = Money::zero();
            foreach ($line->people as $person) {
                if (! $person->formerOwner) {
                    $people[] = $person;
                } elseif ($person->billed > 0) {
                    $amount = self::h($person->billed)->atRate($this->rules->ratePerHour);
                    $formerAmount = $formerAmount->plus($amount);
                    $lines[] = new ShortfallLine($person->name, $line->lot->lotNo, $person->billed, $amount->toFloat(),
                        new ShortfallReason(ShortfallKind::HoursShort, $label, [new BilledPart($person->name, $person->billed, true, false)]), $person->currency ?? '', $person->personId);
                }
            }
            if ($line->mode === BillMode::NotBilled) {
                continue;
            }
            $organisation = $line->kind === LotKind::Organisation;
            $rate = $organisation ? $this->orgRate : $this->rules->ratePerHour;

            if ($line->mode === BillMode::EachHousehold) {
                array_push($lines, ...$this->householdShortfall($line, $people, $rate, $label));

                continue;
            }
            if ($line->mode === BillMode::EachPerson) {
                foreach ($people as $person) {
                    if ($person->billed > 0) {
                        $lines[] = new ShortfallLine($person->name, $line->lot->lotNo, $person->billed,
                            self::h($person->billed)->atRate($rate)->toFloat(), new ShortfallReason(ShortfallKind::HoursShort, $label), payerContactId: $person->personId);
                    }
                }

                continue;
            }
            $amount = self::m($line->amount)->minus($formerAmount);
            if (! $amount->isPositive()) {
                continue;
            }
            $allHours = $organisation && $this->rules->orgBilling === OrgBilling::AllHours ? $this->lineNote($line, NoteKind::OrganisationAllHours) : null;
            $pooled = $line->pooled ? $this->lineNote($line, NoteKind::OrganisationPooled) : null;
            if ($allHours !== null) {
                $hours = $allHours->totalHours?->toFloat() ?? 0.0;
                $reason = new ShortfallReason(ShortfallKind::AllHoursOwed, $label, householdDays: $allHours->householdDays, periodDays: $allHours->days);
            } elseif ($pooled !== null) {
                // The lot's share of the organisation's pooled shortfall, not its people's own (#411).
                $hours = $pooled->hours?->toFloat() ?? 0.0;
                $reason = new ShortfallReason(ShortfallKind::PooledShort, $label, lotNos: $pooled->lotNos);
            } else {
                $hours = $this->billedHours($people)->toFloat();
                $reason = new ShortfallReason(ShortfallKind::HoursShort, $label, $this->billedParts($people));
            }
            $lines[] = new ShortfallLine($line->billTo, $line->lot->lotNo, $hours, $amount->toFloat(), $reason, $line->payerCurrency ?? '', $line->payerContactId);
        }

        return $lines;
    }

    /**
     * The words for the currency an owner pays in. An unknown choice, or the alternative currency
     * with no wh.alt_currency_name in force, stops with a clear message; only such a bill needs the name.
     */
    private function currencyName(?string $currency, string $periodStart): string
    {
        $choice = $currency === null ? null
            : PayCurrency::tryFrom($currency) ?? throw new UnexpectedValueException("Unknown currency '{$currency}' in an owner's currency choice.");
        if ($choice === PayCurrency::Alternative && $this->rules->altCurrencyName === null) {
            throw MissingPolicySetting::for('wh.alt_currency_name', $periodStart);
        }

        return ObligationWords::currency($choice, $this->rules->altCurrencyName);
    }

    /**
     * Whose hours a bill covers: each billed person of $people, a vacant-lot owner named only when
     * several owners of the lot owe its hours.
     *
     * @param  list<PersonLine>  $people  the lot's people billed with the lot (not an owner who sold, #209)
     * @return list<BilledPart>
     */
    private function billedParts(array $people): array
    {
        $owners = count(array_filter($people, fn (PersonLine $p): bool => $p->vacantOwner));
        $parts = [];
        foreach ($people as $person) {
            if ($person->billed > 0) {
                $parts[] = new BilledPart($person->name, $person->billed, $person->vacantOwner, ! $person->vacantOwner || $owners > 1);
            }
        }

        return $parts;
    }

    /**
     * @param  array<int, Hours>  $spare  done hours per person not yet used, filled as owners are met
     */
    private function lotLine(PeriodFacts $f, LotFact $lot, array &$spare): LotLine
    {
        $payer = $this->payer($f, $lot->id);
        $organisation = $payer !== null && $payer->isOrganisation;
        $orgBilling = $organisation ? $this->orgBilling($f, $payer) : null;
        $notBilled = $orgBilling === OrgBilling::None;
        $perPerson = $organisation ? $orgBilling === OrgBilling::Residents : $this->rules->billTo === BillTo::Person;
        $perHousehold = ! $organisation && $this->rules->billTo === BillTo::Household;

        $people = $this->residentLines($f, $lot);

        $kind = $organisation ? LotKind::Organisation : LotKind::Residents;
        $vacant = $this->vacantDays($f, $lot->id);
        if ($vacant > 0) {
            $current = array_map(fn (OwnershipFact $o): int => $o->contactId, $this->currentOwners($f, $lot->id));
            foreach ($this->vacantOwnerDays($f, $lot->id) as [$owner, $days]) {
                $people[] = $this->vacantOwnerLine($f, $owner, $days, $spare, ! in_array($owner->contactId, $current, true));
            }
            if (! $organisation && $payer !== null && $vacant === $f->period->days()) {
                $kind = LotKind::Vacant;
            }
        }
        // An owner who sold during the period gets their own bill for their vacant days (#209); the
        // lot's own billing covers the others.
        $onLot = array_values(array_filter($people, fn (PersonLine $p): bool => ! $p->formerOwner));

        $owed = Hours::sum(array_map(fn (PersonLine $p): Hours => self::h($p->owed), $people));
        $done = Hours::sum(array_map(fn (PersonLine $p): Hours => self::h($p->done), $people));
        $short = Hours::sum(array_map(fn (PersonLine $p): Hours => self::h($p->billed), $people));

        // Where each person or each household gets a bill, the lot's amount is the sum of those bills,
        // each priced on its own, so "To invoice" agrees with the shortfall list to the cent (#206).
        $rate = $organisation ? $this->orgRate : $this->rules->ratePerHour;
        $billedAmount = match (true) {
            $perPerson => Money::sum(array_map(fn (PersonLine $p): Money => self::h($p->billed)->atRate($rate), $onLot)),
            $perHousehold => Money::sum(array_map(fn (array $members): Money => $this->billedHours($members)->atRate($rate), $this->householdGroups($onLot))),
            default => $this->billedHours($onLot)->atRate($rate),
        };

        [$amount, $passOn, $notes, $passOnHours] = $organisation
            ? $this->organisationCharge($f, $lot, $payer, $orgBilling, $this->sumOwed($onLot), $this->sumDone($onLot), $billedAmount)
            : [$billedAmount, Money::zero(), [], null];
        $amount = $amount->plus($this->formerOwnersAmount($people));
        if (! $this->rules->billingOn) {
            $amount = Money::zero();
            $passOn = Money::zero();
        }
        $passOnTo = $passOn->isPositive() ? $this->rules->orgPassOnTo : '';
        if ($passOn->isPositive()) {
            $notes[] = Note::passOn($passOn, $passOnTo);
        }

        $mode = match (true) {
            $notBilled => BillMode::NotBilled,
            $perPerson => BillMode::EachPerson,
            $perHousehold => BillMode::EachHousehold,
            $payer !== null => BillMode::Payer,
            default => BillMode::NoOwner,
        };
        $payerContactId = $payer?->contactId;
        $payerPersonId = $notBilled || $perPerson || $perHousehold || $organisation ? null : $payer?->contactId;
        [$householdPayers, $householdPayerIds] = $perHousehold ? $this->householdPayers($f, $lot, $people, $payer) : [[], []];
        // The owner's currency matters wherever an owner gets a bill: the whole lot's, or the empty-lot hours under household billing.
        $payerCurrency = $notBilled || $perPerson || $payer === null ? null : $this->currencyName($payer->currency, $f->period->start->toDateString());

        return new LotLine($lot, $kind, $mode, $mode === BillMode::Payer ? $payer?->ownerName : null, $payerPersonId, $people,
            $owed->toFloat(), $done->toFloat(), $short->toFloat(), $amount->toFloat(), $passOn->toFloat(), $passOnTo, $notes,
            $householdPayers, $payerCurrency, $mode === BillMode::Payer ? $payerContactId : null, $householdPayerIds,
            countsHouseholds: ! $organisation || in_array($orgBilling, [OrgBilling::Shortfall, OrgBilling::Residents], true),
            passOnHours: $passOn->isPositive() ? $passOnHours?->toFloat() : null);
    }

    /**
     * A line for each person who lived on the lot in the period.
     *
     * @return list<PersonLine>
     */
    private function residentLines(PeriodFacts $f, LotFact $lot): array
    {
        return array_map(fn (array $row): PersonLine => new PersonLine(
            $row['id'], $this->name($f, $row['id']), $row['owed']->toFloat(), $row['done']->toFloat(), $row['short']->toFloat(), $row['notes'], $row['billed']->toFloat(),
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

        return in_array($this->orgBilling($f, $payer), [OrgBilling::AllHours, OrgBilling::None], true);
    }

    /**
     * How this organisation's lots are billed: as the policy says, unless it is exempt. Paying for all hours is
     * part of the deal, so an organisation without it pays for the hours not worked, like any lot owner (#451).
     */
    private function orgBilling(PeriodFacts $f, OwnershipFact $organisation): OrgBilling
    {
        return match ($this->ownArrangement($f, $organisation)) {
            OrgArrangement::Exempt => OrgBilling::None,
            OrgArrangement::MissingHours => OrgBilling::Shortfall,
            default => $this->rules->orgBilling,
        };
    }

    /** The organisation's arrangement where it decides the bill instead of the policy, or null. */
    private function ownArrangement(PeriodFacts $f, OwnershipFact $organisation): ?OrgArrangement
    {
        return match (true) {
            isset($f->exempt[$organisation->contactId]) => OrgArrangement::Exempt,
            $this->rules->orgBilling === OrgBilling::AllHours && ! isset($f->pooling[$organisation->contactId]) => OrgArrangement::MissingHours,
            default => null,
        };
    }

    /**
     * Each resident's owed, done, short and billed hours on the lot. With the household offset,
     * each household's short is shared among its members who are short themselves, in
     * proportion to their own short, the rounding remainder going to the last. The hours that
     * covered a housemate ('lent') come from the members with hours to spare, first from spare
     * hours that could not go to a vacant lot of the member's own, then from vacant-lot owners'
     * (lend()), so the same hours are not spent again on a vacant lot (#197, #328). A member
     * who owes nothing counts all their done hours there, as spare (#197, ruled 17 Dec 2026).
     *
     * @return list<array{id: int, household: int, owed: Hours, done: Hours, short: Hours, notes: list<Note>, billed: Hours, lent: Hours}>
     */
    private function residentRows(PeriodFacts $f, LotFact $lot): array
    {
        $nobodyShort = $this->nobodyShort($f, $lot);
        $rows = [];
        foreach ($this->residents($f, $lot->id) as $personId => $householdId) {
            [$onLot, , $notes] = $this->owe($f, $personId, $lot->id);
            $done = Hours::zero();
            if ($onLot->isPositive()) {
                $overall = $this->owe($f, $personId)[0];
                $done = $this->doneOnLot($f, $personId, $lot->id, $onLot, $overall);
                if ($overall->greaterThan($onLot)) {
                    $notes[] = Note::owedOnAnotherLot();
                }
            } elseif ($this->rules->householdOffset && ! $this->owe($f, $personId)[0]->isPositive() && $this->lastLot($f, $personId) === $lot->id) {
                // Someone who owes nothing (exempt, or in a role that owes no hours) still counts
                // towards their housemates when hours are shared, on the lot they lived on last (#197).
                $done = $this->doneBy($f, $personId);
            }
            $short = $nobodyShort ? Hours::zero() : $onLot->minus($done)->atLeastZero();
            $rows[] = ['id' => $personId, 'household' => $householdId, 'owed' => $onLot, 'done' => $done, 'short' => $short, 'notes' => $notes, 'billed' => $short, 'lent' => Hours::zero()];
        }

        if ($this->rules->householdOffset && ! $nobodyShort) {
            $households = [];
            foreach ($rows as $i => $row) {
                $households[$row['household']][] = $i;
            }
            foreach ($households as $members) {
                $owed = Hours::sum(array_map(fn (int $i): Hours => $rows[$i]['owed'], $members));
                $done = Hours::sum(array_map(fn (int $i): Hours => $rows[$i]['done'], $members));
                $householdShort = $owed->minus($done)->atLeastZero();
                $short = array_values(array_filter($members, fn (int $i): bool => $rows[$i]['short']->isPositive()));
                $ownShort = Hours::sum(array_map(fn (int $i): Hours => $rows[$i]['short'], $short));
                $left = $householdShort;
                foreach ($members as $i) {
                    $rows[$i]['billed'] = Hours::zero();
                }
                foreach ($short as $n => $i) {
                    $part = $n === count($short) - 1 ? $left : $householdShort->share($rows[$i]['short']->hundredths, $ownShort->hundredths);
                    $rows[$i]['billed'] = $part;
                    $left = $left->minus($part);
                }

                // Hours that covered a housemate's short, taken from those with hours to spare (#328,
                // ruled 17 Dec 2026): first the spare that could not go to a vacant lot of the member's
                // own (all of it for a member who owes no vacant-lot hours, the part beyond those hours
                // for one who does), then the spare an owner would put on their vacant lot.
                $covered = $ownShort->minus($householdShort);
                if ($covered->isPositive()) {
                    $free = [];
                    $held = [];
                    foreach ($members as $i) {
                        $spare = $rows[$i]['done']->minus($rows[$i]['owed'])->atLeastZero();
                        $free[$i] = $spare->isPositive() ? $spare->minus($this->vacantHoursOwed($f, $rows[$i]['id']))->atLeastZero() : Hours::zero();
                        $held[$i] = $spare->minus($free[$i]);
                    }
                    foreach ([$free, $held] as $pool) {
                        foreach ($this->lend($covered, $pool, $rows) as $i => $part) {
                            $rows[$i]['lent'] = $rows[$i]['lent']->plus($part);
                            $covered = $covered->minus($part);
                        }
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * What each member of $pool lends towards $needed: all their hours when the pool has no more
     * than that, else a share in proportion to their hours. The members go in order of contact id,
     * and the last of them with hours takes the leftover hundredth, so the shares add up to exactly
     * what is lent (#328).
     *
     * @param  array<int, Hours>  $pool  row index => hours the member can lend
     * @param  list<array{id: int}>  $rows
     * @return array<int, Hours> row index => hours lent
     */
    private function lend(Hours $needed, array $pool, array $rows): array
    {
        $pool = array_filter($pool, fn (Hours $h): bool => $h->isPositive());
        $total = Hours::sum($pool);
        if (! $needed->isPositive() || $total->isZero()) {
            return [];
        }
        if (! $total->greaterThan($needed)) {
            return $pool;
        }
        uksort($pool, fn (int $a, int $b): int => $rows[$a]['id'] <=> $rows[$b]['id']);
        $last = array_key_last($pool);
        $left = $needed;
        $parts = [];
        foreach ($pool as $i => $hours) {
            $parts[$i] = $i === $last ? $left : $needed->share($hours->hundredths, $total->hundredths);
            $left = $left->minus($parts[$i]);
        }

        return $parts;
    }

    /** The vacant-lot hours a person owes this period, on every lot they own while it is without residents. */
    private function vacantHoursOwed(PeriodFacts $f, int $personId): Hours
    {
        $lots = [];
        foreach ($f->ownerships as $o) {
            if ($o->contactId === $personId) {
                $lots[$o->lotId] = true;
            }
        }
        $hours = Hours::zero();
        foreach (array_keys($lots) as $lotId) {
            $vacant = $this->vacantDaysOwed($f, $personId, $lotId);
            if ($vacant > 0) {
                $hours = $hours->plus($this->vacantHours($f, $vacant));
            }
        }

        return $hours;
    }

    /**
     * A mover's done hours on one lot, in proportion to the hours they owe there. Each lot's share is
     * rounded on its own, and one lot takes the leftover hundredth as for the hours owed (settle()),
     * so the lots add up to the done total exactly (#288, #329).
     *
     * Someone living on two lots at once fills one lot after the other instead (fillLots(), #446).
     */
    private function doneOnLot(PeriodFacts $f, int $personId, int $lotId, Hours $onLot, Hours $overall): Hours
    {
        $done = $this->doneBy($f, $personId);
        if (! $overall->greaterThan($onLot)) {
            return $done;
        }
        $lots = $this->owingLots($f, $personId);
        if (! array_key_exists($lotId, $lots)) {
            return $done->share($onLot->hundredths, $overall->hundredths);
        }
        $owed = [];
        foreach (array_keys($lots) as $lot) {
            $owed[$lot] = $lot === $lotId ? $onLot : $this->owe($f, $personId, $lot)[0];
        }
        if ($this->unitsOnLots($f, $personId) > $this->owing($f, $personId)[0]) {
            return $this->fillLots($f, $personId, $owed, $done)[$lotId];
        }

        return $this->settle(array_map(fn (Hours $there): Hours => $done->share($there->hundredths, $overall->hundredths), $owed), $done)[$lotId];
    }

    /**
     * The done hours of someone living on two lots at once, each hour counted on one lot (#446, ruled
     * 1 Jan 2027): first the lots they own themselves, each up to what they owe there, then the others.
     * What is over stays on the last of the others, where it can cover a housemate or go into an
     * organisation's pool; on the last of their own when they own them all. Within each of the two the
     * lots go by the start of the latest stay, as owingLots() gives them. The register refuses a second
     * home at the same time; the old BMS's data has some.
     *
     * @param  array<int, Hours>  $owed  lot id => hours owed there, in the order of owingLots()
     * @return array<int, Hours> lot id => hours done there, which add up to $done
     */
    private function fillLots(PeriodFacts $f, int $personId, array $owed, Hours $done): array
    {
        $own = array_filter($owed, fn (int $lot): bool => $this->ownsInPeriod($f, $personId, $lot), ARRAY_FILTER_USE_KEY);
        $parts = [];
        $left = $done;
        $last = null;
        foreach ($own + $owed as $lot => $hours) {
            $parts[$lot] = $hours->min($left);
            $left = $left->minus($parts[$lot]);
            if ($hours->isPositive()) {
                $last = $lot;
            }
        }
        if ($last !== null) {
            $parts[$last] = $parts[$last]->plus($left);
        }

        return $parts;
    }

    private function ownsInPeriod(PeriodFacts $f, int $personId, int $lotId): bool
    {
        foreach ($f->ownerships as $o) {
            if ($o->lotId === $lotId && $o->contactId === $personId
                && Days::clip([[$o->from, $o->to ?? $f->period->end]], $f->period->start, $f->period->end) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hours of a person's that the household offset used to cover housemates on their home lots.
     */
    private function lentToHousemates(PeriodFacts $f, int $personId): Hours
    {
        $lent = Hours::zero();
        if (! $this->rules->householdOffset) {
            return $lent;
        }
        foreach ($f->lots as $lot) {
            if (! array_key_exists($personId, $this->residents($f, $lot->id))) {
                continue;
            }
            foreach ($this->residentRows($f, $lot) as $row) {
                if ($row['id'] === $personId) {
                    $lent = $lent->plus($row['lent']);
                }
            }
        }

        return $lent;
    }

    /**
     * The personal owner's line for the days the lot is without residents. Their done hours
     * count here only as far as they are not needed on their home lots: not for their own
     * hours there, nor, with the household offset, for a housemate's (#197). Each person has
     * one pool of spare hours. $vacant is the vacant days this owner owes for (#209); $former marks an
     * owner who no longer owns the lot on the period's last day, billed apart.
     *
     * @param  array<int, Hours>  $spare
     */
    private function vacantOwnerLine(PeriodFacts $f, OwnershipFact $owner, int $vacant, array &$spare, bool $former): PersonLine
    {
        $ownerId = $owner->contactId;
        $owed = $this->vacantHours($f, $vacant);
        $spare[$ownerId] ??= $this->doneBy($f, $ownerId)->minus($this->owe($f, $ownerId)[0])->minus($this->lentToHousemates($f, $ownerId))->atLeastZero();
        $done = $spare[$ownerId]->min($owed);
        $spare[$ownerId] = $spare[$ownerId]->minus($done);
        $short = $owed->minus($done)->atLeastZero();

        $currency = $former && $short->isPositive() && $this->rules->billingOn ? $this->currencyName($owner->currency, $f->period->start->toDateString()) : null;

        return new PersonLine($ownerId, $f->people[$ownerId]->name ?? $owner->ownerName, $owed->toFloat(), $done->toFloat(), $short->toFloat(), [
            Note::vacantLotOwner($vacant, $f->period->days()),
        ], $short->toFloat(), vacantOwner: true, formerOwner: $former, currency: $currency);
    }

    /**
     * The amount, pass-on and notes for a lot owned by an organisation. $billed is the price of the
     * hours short, as the lot's bills price them. Billed all hours, it pays wh.hours_per_period for each
     * household for the share of the period someone lived in it (householdDaysLived()), the days of
     * all its households added up and rounded once to the hundredth, as a vacant lot's are (#209, #202).
     *
     * @return array{Money, Money, list<Note>, ?Hours} the last: the hours worked that are passed on, when those are what is
     */
    private function organisationCharge(PeriodFacts $f, LotFact $lot, OwnershipFact $organisation, OrgBilling $orgBilling, Hours $owed, Hours $done, Money $billed): array
    {
        $rate = $this->orgRate;
        $own = $this->ownArrangement($f, $organisation);
        $notes = [Note::organisationBilling($orgBilling, $own)];

        $amount = $orgBilling === OrgBilling::None ? Money::zero() : $billed;
        $passOnHours = $done->min($owed);
        if ($orgBilling === OrgBilling::AllHours) {
            $householdDays = array_values($this->householdDaysLived($f, $lot->id));
            $orgHours = $this->rules->hoursPerPeriod->share(array_sum($householdDays), $f->period->days());
            $notes[] = Note::organisationAllHours($householdDays, $f->period->days(), $this->rules->hoursPerPeriod, $orgHours, $rate,
                PayCurrency::tryFrom((string) $organisation->currency) === PayCurrency::Alternative);
            $amount = $orgHours->atRate($rate);
            $passOnHours = $done->min($orgHours);
        }
        // Without the deal nothing comes in for the hours worked, so there is nothing to pass on (#451).
        $kind = $own === null ? $this->rules->orgPassOn : OrgPassOn::None;
        $passOn = match ($kind) {
            OrgPassOn::Worked => $orgBilling === OrgBilling::None ? Money::zero() : $passOnHours->atRate($rate),
            OrgPassOn::Received => $amount,
            OrgPassOn::None => Money::zero(),
        };

        return [$amount, $passOn, $notes, $kind === OrgPassOn::Worked ? $passOnHours : null];
    }

    /**
     * The lines of the lots an organisation with the deal pays for, pooled (#408, #411). Only under
     * wh.org_billing = shortfall; overview() calls it once every lot's line is made.
     *
     * The lots of each organisation (those whose payer, as payer() finds it, is the organisation) are
     * short together by their people's hours owed less their hours done, never below zero, counting
     * every person but an owner who sold during the period (billed apart, #209), and whether or not the
     * household offset is on: someone who owes nothing brings all their hours, on the lot they lived on
     * last. A person's done hours count once (#197): what they spent on a vacant lot of their own,
     * in this pool or not, is taken out of what they bring to it as a resident, in proportion to the
     * part of their hours they bring; a vacant lot in the pool brings those hours on its own line.
     * The pool is never more than the lots' own shorts added up.
     *
     * The pooled shortfall is spread over the lots in proportion to each lot's own short (spread()).
     * A lot's share is its short (with the bills of owners who sold), its amount at wh.org_rate and
     * its shortfall line; under wh.org_passon = worked it passes on the value of its hours owed less
     * its share, under received its amount. The people's own lines keep their unpooled figures.
     *
     * @param  list<LotLine>  $lines
     * @return list<LotLine>
     */
    private function pool(PeriodFacts $f, array $lines): array
    {
        $pools = [];
        foreach ($lines as $i => $line) {
            if ($line->kind === LotKind::Organisation && $line->payerContactId !== null && isset($f->pooling[$line->payerContactId])) {
                $pools[$line->payerContactId][$i] = $line->lot->id;
            }
        }

        // Hours each person spent on a vacant lot of their own, in a pool or not: their spare hours,
        // which a pool counts on the vacant lot's line and so never again on the person's home lot.
        $spent = [];
        foreach ($lines as $line) {
            foreach ($line->people as $p) {
                if ($p->vacantOwner) {
                    $spent[$p->personId] = ($spent[$p->personId] ?? Hours::zero())->plus(self::h($p->done));
                }
            }
        }

        foreach ($pools as $organisationId => $lots) {
            asort($lots);
            $owed = Hours::zero();
            $done = Hours::zero();
            $residentDone = [];
            $own = [];
            foreach (array_keys($lots) as $i) {
                $people = array_values(array_filter($lines[$i]->people, fn (PersonLine $p): bool => ! $p->formerOwner));
                $own[$i] = $this->billedHours($people);
                foreach ($people as $p) {
                    $owed = $owed->plus(self::h($p->owed));
                    if ($p->vacantOwner) {
                        $done = $done->plus(self::h($p->done));
                    } else {
                        $residentDone[$p->personId] = ($residentDone[$p->personId] ?? Hours::zero())->plus(self::h($p->done));
                    }
                }
            }
            // Someone who owes nothing brings all their hours, once, on the lot they lived on last, as the
            // household offset already counts them (residentRows()); with the offset off their line shows none.
            if (! $this->rules->householdOffset) {
                foreach (array_keys($residentDone) as $personId) {
                    if (! $this->owe($f, $personId)[0]->isPositive() && in_array($this->lastLot($f, $personId), $lots, true)) {
                        $residentDone[$personId] = $this->doneBy($f, $personId);
                    }
                }
            }
            foreach ($residentDone as $personId => $hours) {
                $all = $this->doneBy($f, $personId);
                $spentHere = isset($spent[$personId]) && $all->isPositive() ? $spent[$personId]->share($hours->hundredths, $all->hundredths) : Hours::zero();
                $done = $done->plus($hours->minus($spentHere)->atLeastZero());
            }
            // The cap is only a guard: with every person's hours counted once the pool is never more
            // than the lots' own shorts added up, so it is never expected to bind.
            $short = $owed->minus($done)->atLeastZero()->min(Hours::sum($own));

            $lotNos = array_map(fn (int $i): string => $lines[$i]->lot->lotNo, array_keys($lots));
            foreach ($this->spread($short, $own) as $i => $share) {
                $note = Note::organisationPooled($f->pooling[$organisationId], $lotNos, $owed, $done, $short, $share);
                $lines[$i] = $this->pooledLine($lines[$i], $share, $note);
            }
        }

        return $lines;
    }

    /**
     * A pooled shortfall spread over the lots in proportion to each lot's own short, each share rounded
     * to the hundredth; the short lot with the lowest lot id takes the leftover hundredth (the next one
     * if that would take it below zero; failing every one, the largest shares a hundredth at a time),
     * so the shares add up to the pool exactly. A lot that was not short carries nothing.
     *
     * @param  array<int, Hours>  $own  line index => the lot's own short, by lot id
     * @return array<int, Hours>
     */
    private function spread(Hours $short, array $own): array
    {
        $total = Hours::sum($own);
        $shares = array_map(fn (Hours $h): Hours => $total->isZero() ? Hours::zero() : $short->share($h->hundredths, $total->hundredths), $own);
        $left = $short->minus(Hours::sum($shares));
        foreach ($own as $i => $hours) {
            if ($left->isZero()) {
                break;
            }
            $settled = $shares[$i]->plus($left);
            if ($hours->isPositive() && ($settled->isPositive() || $settled->isZero())) {
                $shares[$i] = $settled;
                $left = Hours::zero();
            }
        }
        // Failing that (a tiny pool, every share rounded up), the largest share takes the leftover a
        // hundredth at a time, the lowest lot id first among equals, so no share goes below zero.
        $step = Hours::of($left->isPositive() ? 1 : -1);
        while (! $left->isZero()) {
            $taker = array_key_first($shares);
            foreach ($shares as $i => $share) {
                if ($share->greaterThan($shares[$taker])) {
                    $taker = $i;
                }
            }
            $shares[$taker] = $shares[$taker]->plus($step);
            $left = $left->minus($step);
        }

        return $shares;
    }

    /**
     * The pass-on of the lots an organisation with the deal pays for, when it pays for all hours and the hours
     * worked are passed on (#448, ruled 1 Jan 2027). Each household's own hours count up to what the organisation
     * pays for it (wh.hours_per_period for the days lived in). What a household did over that fills up the
     * organisation's other households, in the order of the lot numbers, until it is used up. So the organisation's
     * hours worked are passed on, never more than it pays for; what it pays does not change.
     *
     * A person's hours count once (#197): what they spent on a vacant lot of their own is left out, in proportion,
     * and so are the lines of a vacant lot's owner, who owes those hours themselves. Someone who owes nothing
     * brings all their hours, on the lot they lived on last, as in pool().
     *
     * @param  list<LotLine>  $lines
     * @return list<LotLine>
     */
    private function shareWork(PeriodFacts $f, array $lines): array
    {
        $organisations = [];
        $spent = [];
        foreach ($lines as $i => $line) {
            if ($line->kind === LotKind::Organisation && $line->payerContactId !== null && isset($f->pooling[$line->payerContactId])) {
                $organisations[$line->payerContactId][$i] = $line->lot->lotNo;
            }
            foreach ($line->people as $p) {
                if ($p->vacantOwner) {
                    $spent[$p->personId] = ($spent[$p->personId] ?? Hours::zero())->plus(self::h($p->done));
                }
            }
        }

        foreach ($organisations as $organisationId => $lots) {
            uasort($lots, strnatcmp(...));
            $spare = Hours::zero();
            $paid = [];
            $own = [];
            foreach (array_keys($lots) as $i) {
                $paid[$i] = $this->hoursPaidByHousehold($f, $lines[$i]->lot);
                $own[$i] = array_map(fn (): Hours => Hours::zero(), $paid[$i]);
                foreach ($this->hoursByHousehold($f, $lines[$i], $spent) as $household => $done) {
                    $counts = $done->min($paid[$i][$household] ?? Hours::zero());
                    $own[$i][$household] = $counts;
                    $spare = $spare->plus($done->minus($counts));
                }
            }
            foreach (array_keys($lots) as $i) {
                $filled = Hours::zero();
                foreach ($paid[$i] as $household => $hours) {
                    $part = $hours->minus($own[$i][$household])->min($spare);
                    $filled = $filled->plus($part);
                    $spare = $spare->minus($part);
                }
                $lines[$i] = $this->sharedWorkLine($lines[$i], $f->pooling[$organisationId], Hours::sum($own[$i]), $filled, Hours::sum($paid[$i]));
            }
        }

        return $lines;
    }

    /**
     * The hours an organisation pays for on a lot, by household, adding up to what organisationCharge() bills.
     *
     * @return array<int, Hours> by household id, lowest first
     */
    private function hoursPaidByHousehold(PeriodFacts $f, LotFact $lot): array
    {
        $days = $this->householdDaysLived($f, $lot->id);
        ksort($days);
        $share = fn (int $n): Hours => $this->rules->hoursPerPeriod->share($n, $f->period->days());

        return $days === [] ? [] : $this->settle(array_map($share, $days), $share(array_sum($days)));
    }

    /**
     * The hours each household of a lot did in the period (shareWork()).
     *
     * @param  array<int, Hours>  $spent  person id => hours spent on a vacant lot of their own
     * @return array<int, Hours> by household id
     */
    private function hoursByHousehold(PeriodFacts $f, LotLine $line, array $spent): array
    {
        $done = [];
        foreach ($line->people as $p) {
            if ($p->vacantOwner) {
                continue;
            }
            $all = $this->doneBy($f, $p->personId);
            $hours = self::h($p->done);
            // With the household offset off, the line of someone who owes nothing shows no hours (residentRows()).
            if (! $this->rules->householdOffset && ! $this->owe($f, $p->personId)[0]->isPositive() && $this->lastLot($f, $p->personId) === $line->lot->id) {
                $hours = $all;
            }
            if (isset($spent[$p->personId]) && $all->isPositive()) {
                $hours = $hours->minus($spent[$p->personId]->share($hours->hundredths, $all->hundredths))->atLeastZero();
            }
            $done[(int) $p->householdId] = ($done[(int) $p->householdId] ?? Hours::zero())->plus($hours);
        }

        return $done;
    }

    /** An organisation's lot line passing on its households' $own hours and the $filled ones from others (shareWork()). */
    private function sharedWorkLine(LotLine $line, CarbonImmutable $since, Hours $own, Hours $filled, Hours $paid): LotLine
    {
        $passOn = $own->plus($filled)->atRate($this->orgRate);
        $passOnTo = $passOn->isPositive() ? $this->rules->orgPassOnTo : '';
        $notes = array_values(array_filter($line->notes, fn (Note $n): bool => $n->kind !== NoteKind::PassOn));
        $notes[] = Note::organisationSharedWork($since, $own, $filled, $paid);
        if ($passOn->isPositive()) {
            $notes[] = Note::passOn($passOn, $passOnTo);
        }

        return new LotLine($line->lot, $line->kind, $line->mode, $line->payerName, $line->payerPersonId, $line->people,
            $line->owed, $line->done, $line->short, $line->amount, $passOn->toFloat(), $passOnTo, $notes,
            $line->householdPayers, $line->payerCurrency, $line->payerContactId, $line->householdPayerIds,
            passOnHours: $passOn->isPositive() ? $own->plus($filled)->toFloat() : null);
    }

    /** An organisation's lot line carrying $share of its pooled shortfall (pool()). */
    private function pooledLine(LotLine $line, Hours $share, Note $note): LotLine
    {
        $rate = $this->orgRate;
        $people = array_values(array_filter($line->people, fn (PersonLine $p): bool => ! $p->formerOwner));
        $formers = array_values(array_filter($line->people, fn (PersonLine $p): bool => $p->formerOwner));

        $amount = $share->atRate($rate);
        $worked = $this->sumOwed($people)->minus($share)->atLeastZero();
        $passOn = match ($this->rules->orgPassOn) {
            OrgPassOn::Worked => $worked->atRate($rate),
            OrgPassOn::Received => $amount,
            OrgPassOn::None => Money::zero(),
        };
        $amount = $amount->plus($this->formerOwnersAmount($line->people));
        if (! $this->rules->billingOn) {
            $amount = Money::zero();
            $passOn = Money::zero();
        }
        $passOnTo = $passOn->isPositive() ? $this->rules->orgPassOnTo : '';
        $notes = array_values(array_filter($line->notes, fn (Note $n): bool => $n->kind !== NoteKind::PassOn));
        $notes[] = $note;
        if ($passOn->isPositive()) {
            $notes[] = Note::passOn($passOn, $passOnTo);
        }
        $short = $share->plus($this->billedHours($formers));

        return new LotLine($line->lot, $line->kind, $line->mode, $line->payerName, $line->payerPersonId, $line->people,
            $line->owed, $line->done, $short->toFloat(), $amount->toFloat(), $passOn->toFloat(), $passOnTo, $notes,
            $line->householdPayers, $line->payerCurrency, $line->payerContactId, $line->householdPayerIds, pooled: true,
            passOnHours: $passOn->isPositive() && $this->rules->orgPassOn === OrgPassOn::Worked ? $worked->toFloat() : null);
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
     * The lot the person lived on last in the period (the stay that started latest), or null.
     */
    private function lastLot(PeriodFacts $f, int $personId): ?int
    {
        $period = $f->period;
        $last = null;
        foreach ($f->stays as $stay) {
            if ($stay->personId !== $personId || $stay->from > $period->end || ($stay->to !== null && $stay->to < $period->start)) {
                continue;
            }
            if ($last === null || $stay->from >= $last->from) {
                $last = $stay;
            }
        }

        return $last?->lotId;
    }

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

    /**
     * The owner billed for the lot: of those owning it on the last day of the period,
     * the one marked as receiving the invoice, else the longest-standing.
     */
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
     * The owners who owe the lot's vacant-lot hours, each with the vacant days they owe for (#72, #209).
     * Each day the lot is without residents falls on the owners of that day: the one who receives the
     * invoice (else the longest-standing), or every personal owner, as wh.vacant_lot_owners_owing says.
     * A day an organisation is that owner falls on nobody (wh.org_billing decides), and so does a day
     * the lot has no owner. In the order the owners first owned the lot.
     *
     * @return list<array{OwnershipFact, int}>
     */
    private function vacantOwnerDays(PeriodFacts $f, int $lotId): array
    {
        $period = $f->period;
        $days = $period->days();
        $index = fn (CarbonImmutable $day): int => $day < $period->start ? 0 : min($days - 1, Days::between($period->start, $day) - 1);

        $vacant = array_fill(0, $days, true);
        foreach ($f->stays as $stay) {
            if ($stay->lotId !== $lotId || ! in_array($stay->role, $this->rules->rolesOwing, true)) {
                continue;
            }
            foreach (Days::clip([[$stay->from, $stay->to ?? $period->end]], $period->start, $period->end) as [$from, $to]) {
                for ($d = $index($from); $d <= $index($to); $d++) {
                    $vacant[$d] = false;
                }
            }
        }

        $owners = [];
        foreach ($f->ownerships as $o) {
            if ($o->lotId === $lotId && Days::clip([[$o->from, $o->to ?? $period->end]], $period->start, $period->end) !== []) {
                $owners[] = [$o, $index($o->from), $index($o->to ?? $period->end)];
            }
        }
        usort($owners, fn (array $a, array $b): int => $a[0]->from <=> $b[0]->from);

        $owed = [];
        $facts = [];
        foreach ($vacant as $d => $isVacant) {
            if (! $isVacant) {
                continue;
            }
            $present = array_values(array_filter($owners, fn (array $o): bool => $o[1] <= $d && $o[2] >= $d));
            if ($present === []) {
                continue;
            }
            $payer = $present[0][0];
            foreach ($present as [$o]) {
                if ($o->receivesInvoice) {
                    $payer = $o;
                    break;
                }
            }
            if ($payer->isOrganisation) {
                continue;
            }
            $owing = match ($this->rules->vacantLotOwnersOwing) {
                VacantLotOwners::One => [$payer],
                VacantLotOwners::Each => array_filter(array_column($present, 0), fn (OwnershipFact $o): bool => ! $o->isOrganisation),
            };
            $counted = [];
            foreach ($owing as $o) {
                if (isset($counted[$o->contactId])) {
                    continue;
                }
                $counted[$o->contactId] = true;
                $facts[$o->contactId] ??= $o;
                $owed[$o->contactId] = ($owed[$o->contactId] ?? 0) + 1;
            }
        }

        $order = [];
        foreach ($owners as [$o]) {
            if (isset($owed[$o->contactId]) && ! isset($order[$o->contactId])) {
                $order[$o->contactId] = [$facts[$o->contactId], $owed[$o->contactId]];
            }
        }

        return array_values($order);
    }

    /** The vacant days of the lot whose hours the person owes this period (#209). */
    private function vacantDaysOwed(PeriodFacts $f, int $personId, int $lotId): int
    {
        foreach ($this->vacantOwnerDays($f, $lotId) as [$owner, $days]) {
            if ($owner->contactId === $personId) {
                return $days;
            }
        }

        return 0;
    }

    /**
     * Whether the person owes any of the lot's vacant-lot hours this period (#209): they owned it on
     * at least one day it was without residents, as wh.vacant_lot_owners_owing picks the owners of that day.
     */
    public function owesVacantLot(PeriodFacts $f, int $personId, int $lotId): bool
    {
        return $this->vacantDaysOwed($f, $personId, $lotId) > 0;
    }

    /**
     * The price of the bills of the owners who sold during the period, each priced on its own.
     *
     * @param  list<PersonLine>  $people
     */
    private function formerOwnersAmount(array $people): Money
    {
        return Money::sum(array_map(fn (PersonLine $p): Money => $p->formerOwner ? self::h($p->billed)->atRate($this->rules->ratePerHour) : Money::zero(), $people));
    }

    /** @param  list<PersonLine>  $people */
    private function sumOwed(array $people): Hours
    {
        return Hours::sum(array_map(fn (PersonLine $p): Hours => self::h($p->owed), $people));
    }

    /** @param  list<PersonLine>  $people */
    private function sumDone(array $people): Hours
    {
        return Hours::sum(array_map(fn (PersonLine $p): Hours => self::h($p->done), $people));
    }

    private function vacantHours(PeriodFacts $f, int $vacantDays): Hours
    {
        return $this->rules->hoursPerVacantLotPeriod->share($vacantDays, $f->period->days());
    }

    /**
     * The lot's note of a kind: its "all hours" note carries what an organisation billed all hours pays for,
     * its pooled note the lot's share of a pooled shortfall and the lots pooled.
     */
    private function lineNote(LotLine $line, NoteKind $kind): ?Note
    {
        foreach ($line->notes as $note) {
            if ($note->kind === $kind) {
                return $note;
            }
        }

        return null;
    }

    /** The hours credited to the person in the period. */
    private function doneBy(PeriodFacts $f, int $personId): Hours
    {
        return self::h($f->hoursDone[$personId] ?? 0.0);
    }

    /** A figure of a line, which carries hundredths as a plain number, back as Hours (exact). */
    private static function h(float $hours): Hours
    {
        return Hours::fromFloat($hours);
    }

    /** An amount of a line, which carries cents as a plain number, back as Money (exact). */
    private static function m(float $amount): Money
    {
        return Money::fromFloat($amount);
    }

    private function name(PeriodFacts $f, int $personId): string
    {
        return $f->people[$personId]->name ?? "Person {$personId}";
    }

    /**
     * Who receives each household's bill (#72): the resident ticked "receives household bills", else the
     * household's longest-standing resident in the period. A vacant-lot owner line goes to the lot's payer,
     * under household id 0.
     *
     * @param  list<PersonLine>  $people
     * @return array{array<int, string>, array<int, ?int>} the names, and the contact ids (#191), by household id
     */
    private function householdPayers(PeriodFacts $f, LotFact $lot, array $people, ?OwnershipFact $payer): array
    {
        $period = $f->period;
        $stays = array_values(array_filter($f->stays, fn (StayFact $s): bool => $s->lotId === $lot->id
            && $s->from <= $period->end && ($s->to === null || $s->to >= $period->start)));
        usort($stays, fn (StayFact $a, StayFact $b): int => [$a->from, $a->personId] <=> [$b->from, $b->personId]);

        $payers = [];
        $ids = [];
        foreach ($people as $person) {
            if ($person->vacantOwner) {
                $payers[0] = $payer?->ownerName ?? ObligationWords::billTo(BillMode::NoOwner, null);
                $ids[0] = $payer?->contactId;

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
            $ids[$household] = $chosen === null ? $person->personId : $chosen->personId;
        }

        return [$payers, $ids];
    }

    /**
     * One bill line per household that is short, to whoever receives its bills.
     *
     * @param  list<PersonLine>  $people  the lot's people billed with the lot
     * @return list<ShortfallLine>
     */
    private function householdShortfall(LotLine $line, array $people, Money $rate, string $label): array
    {
        $lines = [];
        $owners = array_values(array_filter($people, fn (PersonLine $p): bool => $p->vacantOwner));
        foreach ($this->householdGroups($people) as $household => $members) {
            $hours = $this->billedHours($members);
            // Name the vacant-lot owners on their household's bill only when several of them owe the lot's hours.
            $reason = new ShortfallReason(ShortfallKind::HoursShort, $label, $household === 0 ? $this->billedParts($owners) : $this->billedParts($members));
            $lines[] = new ShortfallLine($line->householdPayers[$household] ?? ObligationWords::noPayer(), $line->lot->lotNo, $hours->toFloat(),
                $hours->atRate($rate)->toFloat(), $reason, $household === 0 ? ($line->payerCurrency ?? '') : '', $line->householdPayerIds[$household] ?? null);
        }

        return $lines;
    }

    /**
     * The people billed, by the household that gets their bill (0: the vacant-lot owner).
     *
     * @param  list<PersonLine>  $people
     * @return array<int, list<PersonLine>>
     */
    private function householdGroups(array $people): array
    {
        $groups = [];
        foreach ($people as $person) {
            if ($person->billed > 0) {
                $groups[$person->vacantOwner ? 0 : (int) $person->householdId][] = $person;
            }
        }

        return $groups;
    }

    /** @param  list<PersonLine>  $people */
    private function billedHours(array $people): Hours
    {
        return Hours::sum(array_map(fn (PersonLine $p): Hours => self::h($p->billed), $people));
    }
}
