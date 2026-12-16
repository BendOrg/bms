<?php

namespace Modules\Core\Seeders;

use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Policies\PolicyRegistry;
use RuntimeException;

/**
 * Shared by the seeders: one accepted, made-up version of a policy, in effect from the first
 * day of a work-hours period. Does nothing if the policy already has a version.
 */
final class PolicySeeding
{
    public const FROM = '2016-07-01';

    /**
     * The made-up values of the settings policies, by policy key, then setting key. CoreSeeder seeds
     * them all; the module seeders use the same values, so a run in either order gives the same versions.
     *
     * @var array<string, array<string, string>>
     */
    public const VALUES = [
        'bms-application' => [
            'core.groups_not_leaving' => 'auditors,bookkeepers',
            'core.leaving_grace_days' => '14',
            'core.leaving_user_months' => '3',
            'core.roll_keep_years' => '7',
            'register.stay_max_months' => '6',
        ],
        'work-contributions' => [
            'wh.period_months' => '6', 'wh.period_starts' => '1,7',
            'wh.hours_per_period' => '24', 'wh.hours_per_vacant_lot_period' => '24', 'wh.vacant_lot_owners_owing' => 'one', 'wh.rate_per_hour' => '25',
            'wh.roles_owing' => 'owner,tenant,family',
            'wh.cutoff_days' => '', 'wh.max_hours_per_day' => '16', 'wh.carry_over' => 'vacant_nonresident',
            'wh.household_offset' => 'no', 'wh.bill_to' => 'lot_owner', 'wh.org_billing' => 'all_hours',
            'wh.org_rate' => '', 'wh.org_passon' => 'worked', 'wh.org_passon_to' => 'BENCH',
            'wh.billing_on' => 'yes',
            'wh.alt_currency_name' => 'Sapphs',
        ],
    ];

    /** Accepts the made-up version of one settings policy, from VALUES. */
    public static function seed(string $policyKey): void
    {
        self::acceptOnce($policyKey, self::VALUES[$policyKey]
            ?? throw new RuntimeException("No made-up values for policy '{$policyKey}'."));
    }

    /** @param array<string, string> $values */
    public static function acceptOnce(string $policyKey, array $values): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }

        $policy = app(PolicyRegistry::class)->row($policyKey);
        if ($policy->versions()->exists()) {
            return;
        }

        $version = new PolicyVersion;
        $version->policy_id = $policy->id;
        $version->number = 1;
        $version->status = PolicyVersion::ACCEPTED;
        $version->adopted_on = self::FROM;
        $version->adopted_by = 'Made-up seed data';
        $version->accepted_on = self::FROM;
        $version->in_effect_from = self::FROM;
        $version->note = 'Made-up seed data';
        $version->save();

        // Made-up data, accepted at once: the seeders are among the few writers outside a draft (#171).
        PolicyVersionSetting::outsideDraft(function () use ($values, $version) {
            foreach ($values as $key => $value) {
                $line = new PolicyVersionSetting;
                $line->policy_version_id = $version->id;
                $line->setting_key = $key;
                $line->value = $value;
                $line->save();
            }
        });
    }
}
