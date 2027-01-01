<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;

/**
 * One reason the calculator gives for a figure: a kind and the values it names. Code that needs to know
 * why branches on $kind; ObligationWords::note() gives the words (#205).
 */
final readonly class Note
{
    /**
     * @param  list<int>  $householdDays
     * @param  list<string>  $lotNos
     */
    private function __construct(
        public NoteKind $kind,
        public ?int $days = null,
        /** The decision behind an exemption, a lot number, or where money is passed on to. */
        public ?string $ref = null,
        public ?OrgBilling $orgBilling = null,
        /** Why an organisation's lot is not billed as the policy says; null when it is (#451). */
        public ?OrgArrangement $arrangement = null,
        /** Days lived in, one per household someone lived in, most first (#202). */
        public array $householdDays = [],
        public ?Hours $hours = null,
        public ?Hours $totalHours = null,
        public ?Money $money = null,
        /** The day an organisation's deal took effect (#411). */
        public ?CarbonImmutable $since = null,
        /** The lots pooled together, by lot id (#411). */
        public array $lotNos = [],
        public ?Hours $owed = null,
        public ?Hours $done = null,
        /** The rate is charged in the alternative currency (#467). */
        public bool $inAlternative = false,
    ) {}

    /** The note in words, for a page. */
    public function words(): string
    {
        return ObligationWords::note($this);
    }

    /** The words for someone who may not see why a person is exempt (`view-exemptions`): without the decision (#440). */
    public function wordsWithoutDecision(): string
    {
        return match ($this->kind) {
            NoteKind::Exempt => 'exempt',
            NoteKind::PartlyExempt => 'partly exempt',
            default => $this->words(),
        };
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

    public static function livesOnSeveralLots(): self
    {
        return new self(NoteKind::LivesOnSeveralLots);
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

    /** @param  ?OrgArrangement  $arrangement  the organisation's own arrangement, when it decides instead of the policy (#451) */
    public static function organisationBilling(OrgBilling $orgBilling, ?OrgArrangement $arrangement = null): self
    {
        return new self(NoteKind::OrganisationBilling, orgBilling: $orgBilling, arrangement: $arrangement);
    }

    /**
     * An organisation paying all hours: $perHousehold for each household for the days someone lived in it,
     * of the period's $periodDays (#202).
     *
     * @param  list<int>  $householdDays  days lived in, one per household someone lived in, most first
     */
    public static function organisationAllHours(array $householdDays, int $periodDays, Hours $perHousehold, Hours $total, Money $rate, bool $inAlternative = false): self
    {
        return new self(NoteKind::OrganisationAllHours, days: $periodDays, householdDays: $householdDays, hours: $perHousehold, totalHours: $total, money: $rate, inAlternative: $inAlternative);
    }

    /**
     * An organisation's lot pooled under its deal from $since (#411): the lots $lotNos together owed $owed and
     * did $done, $short short in all; this lot carries $carried of it.
     *
     * @param  list<string>  $lotNos
     */
    public static function organisationPooled(CarbonImmutable $since, array $lotNos, Hours $owed, Hours $done, Hours $short, Hours $carried): self
    {
        return new self(NoteKind::OrganisationPooled, hours: $carried, totalHours: $short, since: $since, lotNos: $lotNos, owed: $owed, done: $done);
    }

    /**
     * An organisation's lot that shares worked hours under its deal from $since (#448): $own of its households'
     * hours count there and $filled came from other households, of the $paid the organisation pays for.
     */
    public static function organisationSharedWork(CarbonImmutable $since, Hours $own, Hours $filled, Hours $paid): self
    {
        return new self(NoteKind::OrganisationSharedWork, hours: $own, totalHours: $filled, since: $since, owed: $paid, done: $own->plus($filled));
    }

    public static function passOn(Money $amount, string $to): self
    {
        return new self(NoteKind::PassOn, ref: $to, money: $amount);
    }
}
