<?php

namespace Modules\Core\Policies;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Settings\SettingRegistry;

/**
 * Gives a newly defined setting a value in every existing version of its policy, so each version still
 * holds every setting of its policy. A version that already holds the setting is left alone. Run once,
 * by the migration that brings the setting in.
 */
class AddSettingToVersions
{
    public function __construct(private readonly SettingRegistry $settings, private readonly PolicyRegistry $policies) {}

    public function __invoke(string $key, string $value): int
    {
        $policyKey = $this->settings->find($key)->policy;
        $this->policies->find($policyKey);
        // A policy with no row yet has no versions to fill.
        $policy = Policy::query()->where('key', $policyKey)->first();
        if ($policy === null) {
            return 0;
        }

        return DB::transaction(function () use ($policy, $key, $value) {
            $versions = PolicyVersion::query()->where('policy_id', $policy->id)
                ->whereNotIn('id', PolicyVersionSetting::query()->where('setting_key', $key)->select('policy_version_id'))
                ->orderBy('id')->get();
            foreach ($versions as $version) {
                $line = new PolicyVersionSetting;
                $line->policy_version_id = $version->id;
                $line->setting_key = $key;
                $line->value = $value;
                $line->save();
            }

            return $versions->count();
        });
    }
}
