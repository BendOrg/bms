<?php

namespace Modules\WorkHours\tests\Unit;

use Carbon\CarbonImmutable;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;
use Modules\WorkHours\Obligations\BillTo;
use Modules\WorkHours\Obligations\CarryOverRule;
use Modules\WorkHours\Obligations\Facts\ExemptionFact;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\Facts\PersonFact;
use Modules\WorkHours\Obligations\Facts\StayFact;
use Modules\WorkHours\Obligations\OrgBilling;
use Modules\WorkHours\Obligations\OrgPassOn;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodFacts;
use Modules\WorkHours\Obligations\VacantLotOwners;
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

    /** @var array<int, CarbonImmutable> */
    private array $pooling = [];

    /** @var array<int, CarbonImmutable> */
    private array $exempt = [];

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
     * Rules with plain values; pass named overrides. A choice may be given as its setting value.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function rules(array $overrides = []): WorkHoursRules
    {
        $values = array_merge([
            'hoursPerPeriod' => 24.0,
            'hoursPerVacantLotPeriod' => 12.0,
            'vacantLotOwnersOwing' => 'one',
            'ratePerHour' => 30.0,
            'rolesOwing' => ['owner', 'tenant', 'family', 'other'],
            'cutoffDays' => null,
            'maxHoursPerDay' => 12.0,
            'carryOver' => 'none',
            'householdOffset' => false,
            'billTo' => 'lot_owner',
            'orgBilling' => 'none',
            'orgRate' => null,
            'orgPassOn' => 'none',
            'orgPassOnTo' => '',
            'billingOn' => true,
            'altCurrencyName' => 'Sapphs',
        ], $overrides);
        $choices = [
            'vacantLotOwnersOwing' => [VacantLotOwners::class, 'wh.vacant_lot_owners_owing'],
            'carryOver' => [CarryOverRule::class, 'wh.carry_over'],
            'billTo' => [BillTo::class, 'wh.bill_to'],
            'orgBilling' => [OrgBilling::class, 'wh.org_billing'],
            'orgPassOn' => [OrgPassOn::class, 'wh.org_passon'],
        ];
        // Hours and rates may be given as plain numbers.
        foreach (['hoursPerPeriod', 'hoursPerVacantLotPeriod', 'maxHoursPerDay'] as $name) {
            if (is_int($values[$name]) || is_float($values[$name])) {
                $values[$name] = Hours::fromFloat($values[$name]);
            }
        }
        foreach (['ratePerHour', 'orgRate'] as $name) {
            if (is_int($values[$name]) || is_float($values[$name])) {
                $values[$name] = Money::fromFloat($values[$name]);
            }
        }
        foreach ($choices as $name => [$enum, $key]) {
            if (is_string($values[$name])) {
                $values[$name] = WorkHoursRules::choice($enum, $key, $values[$name]);
            }
        }

        return new WorkHoursRules(...$values);
    }

    public function lot(int $id): self
    {
        $this->lots[$id] = new LotFact($id, (string) $id);

        return $this;
    }

    public function person(int $id, ?string $name = null): self
    {
        $this->people[$id] = new PersonFact($id, $name ?? "Person {$id}");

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

    /** The organisation's deal says its lots pool their hours, in effect from that day. */
    public function pools(int $contactId, string $from): self
    {
        $this->pooling[$contactId] = self::day($from);

        return $this;
    }

    /** The organisation pays nothing for work hours from that day. */
    public function exempts(int $contactId, string $from): self
    {
        $this->exempt[$contactId] = self::day($from);

        return $this;
    }

    public function build(): PeriodFacts
    {
        return new PeriodFacts($this->period, $this->lots, $this->people, $this->stays, $this->ownerships, $this->exemptions, $this->hoursDone, $this->pooling, $this->exempt);
    }

    private static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date)->startOfDay();
    }
}
