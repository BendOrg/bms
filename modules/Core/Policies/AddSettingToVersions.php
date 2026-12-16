<?php

namespace Modules\Core\Policies;

use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Settings\SettingRegistry;

/**
 * Gives a newly defined setting a blank value in every existing version of its policy, so each version
 * still holds every setting of its policy. A version that already holds the setting is left alone. Run
 * once, by the migration that brings the setting in, in a migration of its own (no DDL beside it).
 *
 * Only a blank: nobody reviewed these versions with the new setting in them, so a real value would be
 * unreviewed and would reach back to the version's start (#171). A blank reads as missing for the
 * settings that need a value, which stops with a clear message until a new, reviewed version gives one.
 * A key that is no longer defined (renamed or removed since the migration was written) is passed over,
 * so old migrations still run on a fresh database.
 */
class AddSettingToVersions
{
    public function __construct(private readonly SettingRegistry $settings, private readonly PolicyRegistry $policies) {}

    public function __invoke(string $key, string $value = ''): int
    {
        if ($value !== '') {
            throw new LogicException("A new setting goes into existing versions blank only. Give '{$key}' a value in a new draft, which a second person reviews.");
        }
        if (! $this->settings->has($key)) {
            return 0;
        }
        $policyKey = $this->settings->find($key)->policy;
        if (! $this->policies->has($policyKey)) {
            return 0;
        }
        // A policy with no row yet has no versions to fill.
        $policy = Policy::query()->where('key', $policyKey)->first();
        if ($policy === null) {
            return 0;
        }

        return DB::transaction(fn () => PolicyVersionSetting::outsideDraft(function () use ($policy, $key) {
            $versions = PolicyVersion::query()->where('policy_id', $policy->id)
                ->whereNotIn('id', PolicyVersionSetting::query()->where('setting_key', $key)->select('policy_version_id'))
                ->orderBy('id')->get();
            foreach ($versions as $version) {
                $line = new PolicyVersionSetting;
                $line->policy_version_id = $version->id;
                $line->setting_key = $key;
                $line->value = '';
                $line->save();
            }

            return $versions->count();
        }));
    }
}
