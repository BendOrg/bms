<?php

namespace Modules\WorkHours\tests\Unit;

use Carbon\CarbonImmutable;
use Modules\WorkHours\Obligations\Facts\ExemptionFact;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\Facts\PersonFact;
use Modules\WorkHours\Obligations\Facts\StayFact;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodFacts;
use Modules\WorkHours\Obligations\WorkHoursRules;

/**
 * Builds made-up period facts and rules for the calculator's tests.
 */
final class FactsBuilder
{
    /** @var array<int, LotFact> */
    private array $lots = [];

    /** @var array<int, PersonFact> */
    private array $people = [];

    /** @var list<StayFact> */
    private array $stays = [];

    /** @var list<OwnershipFact> */
    private array $ownerships = [];

    /** @var list<ExemptionFact> */
    private array $exemptions = [];

    /** @var array<int, float> */
    private array $hoursDone = [];

    private function __construct(private readonly Period $period) {}

    public static function period(string $start, string $end): self
    {
        return new self(new Period(self::day($start), self::day($end)));
    }

    /** The half-year Jul–Dec 2026 (184 days). */
    public static function halfYear(): self
    {
        return self::period('2026-07-01', '2026-12-31');
    }

    /**
     * Rules with plain values; pass named overrides.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function rules(array $overrides = []): WorkHoursRules
    {
        return new WorkHoursRules(...array_merge([
            'hoursPerPeriod' => 24.0,
            'hoursPerVacantLotPeriod' => 12.0,
            'vacantLotOwnersOwing' => 'one',
            'ratePerHour' => 30.0,
            'adultAge' => 18,
            'exemptFromAge' => null,
            'rolesOwing' => ['owner', 'tenant', 'family', 'other'],
            'cutoffDays' => null,
            'maxHoursPerDay' => 12.0,
            'carryOver' => 'none',
            'householdOffset' => false,
            'billTo' => 'owner',
            'orgBilling' => 'none',
            'orgRate' => null,
            'orgPassOn' => 'none',
            'orgPassOnTo' => '',
            'billingOn' => true,
            'altCurrencyName' => 'Sapphs',
        ], $overrides));
    }

    public function lot(int $id, int $workHourHouseholds = 1): self
    {
        $this->lots[$id] = new LotFact($id, (string) $id, $workHourHouseholds);

        return $this;
    }

    public function person(int $id, ?string $birthDate = '1980-01-01', ?string $name = null): self
    {
        $this->people[$id] = new PersonFact($id, $name ?? "Person {$id}", $birthDate === null ? null : self::day($birthDate));

        return $this;
    }

    public function stay(int $personId, int $lotId, string $role, string $from, ?string $to = null, ?int $householdId = null, bool $receivesBills = false): self
    {
        if (! isset($this->lots[$lotId])) {
            $this->lot($lotId);
        }
        $this->stays[] = new StayFact($personId, $lotId, $householdId ?? $lotId, $role, self::day($from), $to === null ? null : self::day($to), $receivesBills);

        return $this;
    }

    public function owner(int $lotId, int $contactId, string $from, ?string $to = null, bool $organisation = false, bool $receivesInvoice = true, ?string $currency = null): self
    {
        $name = $organisation ? "Organisation {$contactId}" : "Person {$contactId}";
        $this->ownerships[] = new OwnershipFact($lotId, $contactId, $organisation, $name, $receivesInvoice, self::day($from), $to === null ? null : self::day($to), $currency);

        return $this;
    }

    public function exemption(int $personId, string $from, ?string $to, float $share, string $decisionRef): self
    {
        $this->exemptions[] = new ExemptionFact($personId, self::day($from), $to === null ? null : self::day($to), $share, $decisionRef);

        return $this;
    }

    public function done(int $personId, float $hours): self
    {
        $this->hoursDone[$personId] = $hours;

        return $this;
    }

    public function build(): PeriodFacts
    {
        return new PeriodFacts($this->period, $this->lots, $this->people, $this->stays, $this->ownerships, $this->exemptions, $this->hoursDone);
    }

    private static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date)->startOfDay();
    }
}
