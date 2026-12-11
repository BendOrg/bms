<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;

/**
 * Every rule value in force on the first day of a period. Nothing is defaulted.
 */
final readonly class WorkHoursRules
{
    /**
     * @param  list<string>  $rolesOwing
     */
    public function __construct(
        public float $hoursPerPeriod,
        public float $hoursPerVacantLotPeriod,
        public string $vacantLotOwnersOwing,
        public float $ratePerHour,
        public int $adultAge,
        public ?int $exemptFromAge,
        public array $rolesOwing,
        public ?int $cutoffDays,
        public float $maxHoursPerDay,
        public string $carryOver,
        public bool $householdOffset,
        public string $billTo,
        public string $orgBilling,
        public ?float $orgRate,
        public string $orgPassOn,
        public string $orgPassOnTo,
        public bool $billingOn,
        /** Null when no setting is in force or it is blank: only a bill paid in the alternative currency needs it. */
        public ?string $altCurrencyName,
    ) {}

    private static function optionalText(PolicySettings $s, string $key, CarbonImmutable $on): ?string
    {
        try {
            return trim($s->get($key, $on)) ?: null;
        } catch (MissingPolicySetting) {
            return null;
        }
    }

    public static function forPeriod(Period $p, PolicySettings $s): self
    {
        $on = $p->start;

        $optionalInt = fn (string $key): ?int => trim($s->get($key, $on)) === '' ? null : (int) $s->number($key, $on);

        $roles = array_values(array_filter(
            array_map('trim', explode(',', $s->get('wh.roles_owing', $on))),
            fn (string $role): bool => $role !== '',
        ));

        return new self(
            hoursPerPeriod: $s->number('wh.hours_per_period', $on),
            hoursPerVacantLotPeriod: $s->number('wh.hours_per_vacant_lot_period', $on),
            vacantLotOwnersOwing: trim($s->get('wh.vacant_lot_owners_owing', $on)),
            ratePerHour: $s->number('wh.rate_per_hour', $on),
            adultAge: (int) $s->number('wh.adult_age', $on),
            exemptFromAge: $optionalInt('wh.exempt_from_age'),
            rolesOwing: $roles,
            cutoffDays: $optionalInt('wh.cutoff_days'),
            maxHoursPerDay: $s->number('wh.max_hours_per_day', $on),
            carryOver: trim($s->get('wh.carry_over', $on)),
            householdOffset: $s->yes('wh.household_offset', $on),
            billTo: trim($s->get('wh.bill_to', $on)),
            orgBilling: trim($s->get('wh.org_billing', $on)),
            orgRate: trim($s->get('wh.org_rate', $on)) === '' ? null : $s->number('wh.org_rate', $on),
            orgPassOn: trim($s->get('wh.org_passon', $on)),
            orgPassOnTo: trim($s->get('wh.org_passon_to', $on)),
            billingOn: $s->yes('wh.billing_on', $on),
            altCurrencyName: self::optionalText($s, 'wh.alt_currency_name', $on),
        );
    }
}
