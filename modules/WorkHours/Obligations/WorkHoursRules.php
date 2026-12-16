<?php

namespace Modules\WorkHours\Obligations;

use Modules\Core\Models\PolicyVersion;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\VersionValues;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;

/**
 * Every rule value of the Work Contributions Policy version a period runs under. Nothing is defaulted.
 * The choice settings are parsed into enums here, once, so an unknown value stops when the rules are
 * read, with the setting's name, and not deep in a calculation (#205). Hours and rates are read
 * into Hours and Money, so the calculation adds them exactly and rounds once (#206).
 */
final readonly class WorkHoursRules
{
    /**
     * @param  list<string>  $rolesOwing
     */
    public function __construct(
        public Hours $hoursPerPeriod,
        public Hours $hoursPerVacantLotPeriod,
        public VacantLotOwners $vacantLotOwnersOwing,
        public Money $ratePerHour,
        public array $rolesOwing,
        public ?int $cutoffDays,
        public Hours $maxHoursPerDay,
        public CarryOverRule $carryOver,
        public bool $householdOffset,
        public BillTo $billTo,
        public OrgBilling $orgBilling,
        public ?Money $orgRate,
        public OrgPassOn $orgPassOn,
        public string $orgPassOnTo,
        public bool $billingOn,
        /** Null when no setting is in force or it is blank: only a bill paid in the alternative currency needs it. */
        public ?string $altCurrencyName,
    ) {}

    /**
     * A choice setting's value as its enum; an unknown value stops with the setting's name.
     *
     * @template T of \BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    public static function choice(string $enum, string $key, string $value): \BackedEnum
    {
        return $enum::tryFrom(trim($value))
            ?? throw UnknownSettingValue::of($key, trim($value));
    }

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
        // Read once a request: recording one line asks for the same rules several times (#208).
        return app(RequestMemo::class)->rules($p, fn (): self => self::read($p, $s));
    }

    private static function read(Period $p, PolicySettings $s): self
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
            hoursPerPeriod: Hours::fromFloat($v->number('wh.hours_per_period')),
            hoursPerVacantLotPeriod: Hours::fromFloat($v->number('wh.hours_per_vacant_lot_period')),
            vacantLotOwnersOwing: self::choice(VacantLotOwners::class, 'wh.vacant_lot_owners_owing', $v->get('wh.vacant_lot_owners_owing')),
            ratePerHour: Money::of($v->money('wh.rate_per_hour')),
            rolesOwing: $roles,
            cutoffDays: $optionalInt('wh.cutoff_days'),
            maxHoursPerDay: Hours::fromFloat($v->number('wh.max_hours_per_day')),
            carryOver: self::choice(CarryOverRule::class, 'wh.carry_over', $v->get('wh.carry_over')),
            householdOffset: $v->yes('wh.household_offset'),
            billTo: self::choice(BillTo::class, 'wh.bill_to', $v->get('wh.bill_to')),
            orgBilling: self::choice(OrgBilling::class, 'wh.org_billing', $v->get('wh.org_billing')),
            orgRate: trim($v->get('wh.org_rate')) === '' ? null : Money::of($v->money('wh.org_rate')),
            orgPassOn: self::choice(OrgPassOn::class, 'wh.org_passon', $v->get('wh.org_passon')),
            orgPassOnTo: trim($v->get('wh.org_passon_to')),
            billingOn: $v->yes('wh.billing_on'),
            altCurrencyName: self::optionalText($v, 'wh.alt_currency_name'),
        );
    }
}
