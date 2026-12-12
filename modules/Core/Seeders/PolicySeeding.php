<?php

namespace Modules\Core\Seeders;

use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Policies\PolicyRegistry;

/**
 * Shared by the seeders: one accepted, made-up version of a policy, in effect from the first
 * day of a work-hours period. Does nothing if the policy already has a version.
 */
final class PolicySeeding
{
    public const FROM = '2016-07-01';

    /** @param array<string, string> $values */
    public static function acceptOnce(string $policyKey, array $values): void
    {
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

        foreach ($values as $key => $value) {
            $line = new PolicyVersionSetting;
            $line->policy_version_id = $version->id;
            $line->setting_key = $key;
            $line->value = $value;
            $line->save();
        }
    }
}
