<?php

namespace Tests\Support;

/**
 * Saves every work-hours rule from one date, for feature tests that need the
 * recording window or another rule read from the settings.
 */
final class WorkHoursRulesFixture
{
    /**
     * @param  array<string, string>  $overrides  setting key => value
     */
    public static function save(array $overrides = [], string $from = '2016-07-01'): void
    {
        $lines = array_merge([
            'wh.period_months' => '6', 'wh.period_starts' => '1,7',
            'wh.hours_per_period' => '20', 'wh.hours_per_vacant_lot_period' => '10', 'wh.vacant_lot_owners_owing' => 'one', 'wh.rate_per_hour' => '25',
            'wh.roles_owing' => 'owner,tenant',
            'wh.cutoff_days' => '30', 'wh.max_hours_per_day' => '16', 'wh.paper_sheet_log_days' => '7', 'wh.member_tasks_approved' => 'yes', 'wh.carry_over' => 'none',
            'wh.household_offset' => 'yes', 'wh.bill_to' => 'lot_owner', 'wh.org_billing' => 'shortfall',
            'wh.org_rate' => '', 'wh.org_passon' => 'worked', 'wh.org_passon_to' => 'the group',
            'wh.billing_on' => 'no',
            'wh.alt_currency_name' => 'Sapphs',
        ], $overrides);

        PolicyFixture::accept('work-contributions', $lines, $from);
    }
}
