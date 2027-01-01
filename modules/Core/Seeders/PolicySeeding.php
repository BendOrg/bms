<?php

namespace Modules\Core\Seeders;

use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\SettingRegistry;
use RuntimeException;

/**
 * Shared by the seeders: one accepted, made-up version of a policy, in effect from the first
 * day of a work-hours period. Does nothing if the policy already has a version.
 */
final class PolicySeeding
{
    public const FROM = '2016-07-01';

    /**
     * The made-up values of a settings policy, setting key => value, by key.
     * Each module gives the values of its own settings (SettingRegistry::demoValues); CoreSeeder seeds
     * every policy, and the module seeders use the same values, so a run in either order gives the same versions.
     *
     * @return array<string, string>
     */
    public static function values(string $policyKey): array
    {
        $settings = app(SettingRegistry::class);
        $values = [];
        foreach ($settings->forPolicy($policyKey) as $setting) {
            $values[$setting->key] = $settings->demoValue($setting->key)
                ?? throw new RuntimeException("No made-up value for the setting '{$setting->key}' of policy '{$policyKey}'.");
        }
        ksort($values);

        return $values;
    }

    /** Accepts the made-up version of one settings policy, from values(). */
    public static function seed(string $policyKey, string $from = self::FROM): void
    {
        self::acceptOnce($policyKey, self::values($policyKey), $from);
    }

    /** @param array<string, string> $values */
    public static function acceptOnce(string $policyKey, array $values, string $from = self::FROM): void
    {
        SeedGuard::refuseProduction();

        self::accept($policyKey, $values, $from, onlyAsFirst: true);
    }

    /**
     * Accepts one more made-up version after the policy's latest, in effect from a later day.
     *
     * @param  array<string, string>  $values
     */
    public static function acceptNext(string $policyKey, array $values, string $from): void
    {
        SeedGuard::refuseProduction();
        self::accept($policyKey, $values, $from, onlyAsFirst: false);
    }

    /** @param array<string, string> $values */
    private static function accept(string $policyKey, array $values, string $from, bool $onlyAsFirst): void
    {
        $policy = app(PolicyRegistry::class)->row($policyKey);
        if ($onlyAsFirst && $policy->versions()->exists()) {
            return;
        }

        $version = new PolicyVersion;
        $version->policy_id = $policy->id;
        $version->number = (int) $policy->versions()->max('number') + 1;
        $version->status = PolicyVersion::ACCEPTED;
        $version->adopted_on = $from;
        $version->adopted_by = 'Made-up seed data';
        $version->accepted_on = $from;
        $version->in_effect_from = $from;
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
