<?php

namespace Modules\WorkHours\Obligations;

use Modules\Core\Models\PolicyVersion;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\VersionValues;

/**
 * Every rule value of the Work Contributions Policy version a period runs under. Nothing is defaulted.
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

    private static function optionalText(VersionValues $v, string $key): ?string
    {
        try {
            return trim($v->get($key)) ?: null;
        } catch (MissingPolicySetting) {
            return null;
        }
    }

    /**
     * The rules of a period: those of the version it was minted with, or for a period not
     * stored yet, of the version in force on its start date as far as is known today.
     */
    public static function forPeriod(Period $p, PolicySettings $s): self
    {
        $version = $p->versionId !== null
            ? PolicyVersion::query()->with('policy')->findOrFail($p->versionId)
            : $s->versionInForce(PeriodMinter::POLICY, $p->start);
        if ($version === null) {
            throw MissingPolicySetting::for('wh.hours_per_period', $p->start->toDateString());
        }
        $v = new VersionValues($version);

        $optionalInt = fn (string $key): ?int => trim($v->get($key)) === '' ? null : (int) $v->number($key);

        $roles = array_values(array_filter(
            array_map('trim', explode(',', $v->get('wh.roles_owing'))),
            fn (string $role): bool => $role !== '',
        ));

        return new self(
            hoursPerPeriod: $v->number('wh.hours_per_period'),
            hoursPerVacantLotPeriod: $v->number('wh.hours_per_vacant_lot_period'),
            vacantLotOwnersOwing: trim($v->get('wh.vacant_lot_owners_owing')),
            ratePerHour: $v->number('wh.rate_per_hour'),
            adultAge: (int) $v->number('wh.adult_age'),
            exemptFromAge: $optionalInt('wh.exempt_from_age'),
            rolesOwing: $roles,
            cutoffDays: $optionalInt('wh.cutoff_days'),
            maxHoursPerDay: $v->number('wh.max_hours_per_day'),
            carryOver: trim($v->get('wh.carry_over')),
            householdOffset: $v->yes('wh.household_offset'),
            billTo: trim($v->get('wh.bill_to')),
            orgBilling: trim($v->get('wh.org_billing')),
            orgRate: trim($v->get('wh.org_rate')) === '' ? null : $v->number('wh.org_rate'),
            orgPassOn: trim($v->get('wh.org_passon')),
            orgPassOnTo: trim($v->get('wh.org_passon_to')),
            billingOn: $v->yes('wh.billing_on'),
            altCurrencyName: self::optionalText($v, 'wh.alt_currency_name'),
        );
    }
}
