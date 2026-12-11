<?php

namespace Modules\WorkHours\Reports;

use Modules\WorkHours\Obligations\WorkHoursRules;

/**
 * The work-hours settings in force for a period, worded for the print header. Values come from the rules.
 */
final class SettingsInForce
{
    /** @return list<array{label: string, value: string}> */
    public static function for(WorkHoursRules $r): array
    {
        $yes = fn (bool $on): string => $on ? 'Yes' : 'No';
        $words = fn (string $value): string => str_replace('_', ' ', $value);
        $number = fn (float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        $money = fn (float $value): string => '$'.number_format($value, 2);

        return [
            ['label' => 'Hours owed per adult each period', 'value' => $number($r->hoursPerPeriod)],
            ['label' => 'Hours owed per vacant lot each period', 'value' => $number($r->hoursPerVacantLotPeriod)],
            ['label' => 'Owners who owe hours for an empty lot', 'value' => $words($r->vacantLotOwnersOwing)],
            ['label' => 'Name of the alternative currency', 'value' => $r->altCurrencyName ?? 'not set'],
            ['label' => 'Dollars per hour not worked', 'value' => $money($r->ratePerHour)],
            ['label' => 'Age at which hours are owed', 'value' => (string) $r->adultAge],
            ['label' => 'Age from which hours are no longer owed', 'value' => $r->exemptFromAge === null ? 'No upper age' : (string) $r->exemptFromAge],
            ['label' => 'Roles that owe hours', 'value' => implode(', ', $r->rolesOwing)],
            ['label' => 'Days a period stays open after it ends', 'value' => $r->cutoffDays === null ? 'Not set' : (string) $r->cutoffDays],
            ['label' => 'Most hours recorded for one person in a day', 'value' => $number($r->maxHoursPerDay)],
            ['label' => 'Extra hours carried over', 'value' => $words($r->carryOver)],
            ['label' => 'Hours worked offset others in the household', 'value' => $yes($r->householdOffset)],
            ['label' => 'Bill goes to', 'value' => $words($r->billTo)],
            ['label' => 'Work for organisations is billed', 'value' => $words($r->orgBilling)],
            ['label' => 'Dollars per hour billed to an organisation', 'value' => $r->orgRate === null ? 'The normal rate' : $money($r->orgRate)],
            ['label' => 'Organisation work passed on', 'value' => $words($r->orgPassOn).' to '.$r->orgPassOnTo],
            ['label' => 'Bills for hours not worked', 'value' => $r->billingOn ? 'On' : 'Off'],
        ];
    }
}
