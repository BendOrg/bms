<?php

namespace Tests\Support;

use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Policies\PolicyRegistry;

/**
 * Writes accepted policy versions straight through the models, without the draft checks.
 */
final class PolicyFixture
{
    /** @param array<string, string> $values */
    public static function accept(string $policyKey, array $values, string $inEffectFrom = '2016-07-01', ?string $adoptedBy = 'Test'): PolicyVersion
    {
        $policy = app(PolicyRegistry::class)->row($policyKey);

        $version = new PolicyVersion;
        $version->policy_id = $policy->id;
        $version->number = ((int) $policy->versions()->max('number')) + 1;
        $version->status = PolicyVersion::ACCEPTED;
        $version->adopted_on = $inEffectFrom;
        $version->adopted_by = $adoptedBy ?? 'Test';
        $version->accepted_on = $inEffectFrom;
        $version->in_effect_from = $inEffectFrom;
        $version->note = 'Test decision';
        $version->save();

        PolicyVersionSetting::outsideDraft(function () use ($values, $version) {
            foreach ($values as $key => $value) {
                $line = new PolicyVersionSetting;
                $line->policy_version_id = $version->id;
                $line->setting_key = $key;
                $line->value = (string) $value;
                $line->save();
            }
        });

        return $version;
    }

    /**
     * A draft, as entered but not reviewed, with its values. No checks: for tests of what a draft,
     * a rejected or a withdrawn version does.
     *
     * @param  array<string, string>  $values
     */
    public static function draft(string $policyKey, array $values, string $inEffectFrom = '2016-07-01'): PolicyVersion
    {
        $policy = app(PolicyRegistry::class)->row($policyKey);

        $version = new PolicyVersion;
        $version->policy_id = $policy->id;
        $version->number = ((int) $policy->versions()->max('number')) + 1;
        $version->status = PolicyVersion::DRAFT;
        $version->adopted_on = $inEffectFrom;
        $version->adopted_by = 'Test';
        $version->in_effect_from = $inEffectFrom;
        $version->note = 'Test decision';
        $version->save();

        foreach ($values as $key => $value) {
            $line = new PolicyVersionSetting;
            $line->policy_version_id = $version->id;
            $line->setting_key = $key;
            $line->value = (string) $value;
            $line->save();
        }

        return $version;
    }

    /** @param array<string, string> $overrides */
    public static function change(string $policyKey, array $overrides, string $inEffectFrom): PolicyVersion
    {
        $policy = app(PolicyRegistry::class)->row($policyKey);
        $current = PolicyVersion::inForce($policy, $inEffectFrom)
            ?? throw new \LogicException("No version of {$policyKey} in force on {$inEffectFrom} to copy.");

        return self::accept($policyKey, array_merge($current->values(), $overrides), $inEffectFrom);
    }

    /**
     * Adds or overrides some values from a date, keeping whatever the version in force already holds.
     *
     * @param  array<string, string>  $values
     */
    public static function set(string $policyKey, array $values, string $inEffectFrom = '2016-07-01'): PolicyVersion
    {
        $policy = app(PolicyRegistry::class)->row($policyKey);
        $current = PolicyVersion::inForce($policy, $inEffectFrom);

        return self::accept($policyKey, array_merge($current?->values() ?? [], $values), $inEffectFrom);
    }
}
