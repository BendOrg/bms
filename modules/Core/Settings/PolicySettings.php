<?php

namespace Modules\Core\Settings;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Policies\PolicyRegistry;

/**
 * Reads the value in force on a date, from the accepted version of the setting's
 * policy with the latest "in effect from" on or before the date. There is no
 * default: a missing setting stops with MissingPolicySetting.
 */
class PolicySettings
{
    use ReadsSettingValues;

    public function __construct(private readonly SettingRegistry $registry, private readonly PolicyRegistry $policies) {}

    public function get(string $key, CarbonInterface|string|null $on = null): string
    {
        $policyKey = $this->registry->find($key)->policy;
        $date = $this->dateOf($on);

        // One query: the value in the accepted version of the policy with the latest start on or before the date.
        $value = PolicyVersionSetting::query()
            ->where('setting_key', $key)
            ->where('policy_version_id', PolicyVersion::query()
                ->select('policy_versions.id')
                ->join('policies', 'policies.id', '=', 'policy_versions.policy_id')
                ->where('policies.key', $policyKey)
                ->where('policy_versions.status', PolicyVersion::ACCEPTED)
                ->where('policy_versions.in_effect_from', '<=', $date)
                ->orderByDesc('policy_versions.in_effect_from')
                ->orderByDesc('policy_versions.id')
                ->limit(1))
            ->value('value');

        if ($value === null) {
            throw MissingPolicySetting::for($key, $date);
        }

        return (string) $value;
    }

    /**
     * The "in effect from" of the first accepted version of the setting's policy, or null when there is none.
     * A record dated before it (a resident who moved in years ago) reads the setting on this date instead.
     */
    public function firstInEffectFrom(string $key): ?string
    {
        $first = PolicyVersion::query()
            ->join('policies', 'policies.id', '=', 'policy_versions.policy_id')
            ->where('policies.key', $this->registry->find($key)->policy)
            ->where('policy_versions.status', PolicyVersion::ACCEPTED)
            ->min('policy_versions.in_effect_from');

        return $first === null ? null : substr((string) $first, 0, 10);
    }

    public function versionInForce(string $policyKey, CarbonInterface|string|null $on = null): ?PolicyVersion
    {
        return PolicyVersion::inForce($this->policies->row($policyKey), $this->dateOf($on));
    }

    public function number(string $key, CarbonInterface|string|null $on = null): float
    {
        return $this->parseNumber($key, $this->get($key, $on));
    }

    public function yes(string $key, CarbonInterface|string|null $on = null): bool
    {
        return $this->parseYes($key, $this->get($key, $on));
    }

    public function months(string $key, CarbonInterface|string|null $on = null): array
    {
        return $this->parseMonths($key, $this->get($key, $on));
    }

    private function dateOf(CarbonInterface|string|null $on): string
    {
        $tz = config('app.timezone');
        if ($on === null) {
            return Carbon::today($tz)->toDateString();
        }
        if ($on instanceof CarbonInterface) {
            return Carbon::instance($on)->setTimezone($tz)->toDateString();
        }

        return Carbon::parse($on, $tz)->toDateString();
    }
}
