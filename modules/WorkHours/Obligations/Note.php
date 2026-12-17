<?php

namespace Modules\WorkHours\Obligations;

use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;

/**
 * One reason the calculator gives for a figure: a kind and the values it names. Code that needs to know
 * why branches on $kind; ObligationWords::note() gives the words (#205).
 */
final readonly class Note
{
    private function __construct(
        public NoteKind $kind,
        public ?int $days = null,
        /** The decision behind an exemption, a lot number, or where money is passed on to. */
        public ?string $ref = null,
        public ?OrgBilling $orgBilling = null,
        public ?int $households = null,
        public ?Hours $hours = null,
        public ?Hours $totalHours = null,
        public ?Money $money = null,
    ) {}

    /** The note in words, for a page. */
    public function words(): string
    {
        return ObligationWords::note($this);
    }

    public static function notOwingRole(): self
    {
        return new self(NoteKind::NotOwingRole);
    }

    public static function exempt(string $decisionRef, bool $full): self
    {
        return new self($full ? NoteKind::Exempt : NoteKind::PartlyExempt, ref: $decisionRef);
    }

    public static function partOfPeriod(int $days): self
    {
        return new self(NoteKind::PartOfPeriod, days: $days);
    }

    public static function owedOnAnotherLot(): self
    {
        return new self(NoteKind::OwedOnAnotherLot);
    }

    /** The vacant-lot owner's line; $vacantDays equal to the period's days means without residents all period. */
    public static function vacantLotOwner(int $vacantDays, int $periodDays): self
    {
        return $vacantDays === $periodDays
            ? new self(NoteKind::OwnerOfVacantLot)
            : new self(NoteKind::OwnerWhileWithoutResidents, days: $vacantDays);
    }

    /** My hours: the person owns lot $lotNo while it is without residents. */
    public static function ownsLotWithoutResidents(string $lotNo, int $vacantDays, int $periodDays): self
    {
        return $vacantDays < $periodDays
            ? new self(NoteKind::OwnsLotWithoutResidents, days: $vacantDays, ref: $lotNo)
            : new self(NoteKind::OwnsLotWithNoResidents, ref: $lotNo);
    }

    public static function organisationBilling(OrgBilling $orgBilling): self
    {
        return new self(NoteKind::OrganisationBilling, orgBilling: $orgBilling);
    }

    public static function organisationAllHours(int $households, Hours $perHousehold, Hours $total, Money $rate): self
    {
        return new self(NoteKind::OrganisationAllHours, households: $households, hours: $perHousehold, totalHours: $total, money: $rate);
    }

    public static function passOn(Money $amount, string $to): self
    {
        return new self(NoteKind::PassOn, ref: $to, money: $amount);
    }
}
