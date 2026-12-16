<?php

namespace Modules\Core\Policies;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use RuntimeException;

/**
 * Turns the old dated lines in policy_settings into accepted policy versions.
 *
 * For each policy and each date on which one of its not-withdrawn lines starts, one version
 * holds the value of every setting of that policy in force on that date. It copies what is
 * there and applies none of the checks on a draft.
 */
class MoveSettingLines
{
    public function __construct(private readonly PolicyRegistry $policies, private readonly SettingRegistry $settings) {}

    public function __invoke(): void
    {
        $lines = PolicySetting::query()->current()->orderBy('id')->get();
        if ($lines->isEmpty()) {
            return;
        }

        $known = array_keys($this->settings->all());
        $unknown = $lines->pluck('setting_key')->unique()->diff($known)->values()->all();
        if ($unknown !== []) {
            throw new RuntimeException('Cannot move the old policy settings into versions: no policy defines '.implode(', ', $unknown).'. Nothing was changed.');
        }

        // The old lines were decided before; they are copied as they are, outside a draft (#171).
        DB::transaction(fn () => PolicyVersionSetting::outsideDraft(function () use ($lines) {
            foreach (array_keys($this->policies->all()) as $policyKey) {
                $keys = array_map(fn (SettingDefinition $s) => $s->key, $this->settings->forPolicy($policyKey));
                $mine = $lines->filter(fn (PolicySetting $l) => in_array($l->setting_key, $keys, true));
                if ($mine->isEmpty()) {
                    continue;
                }
                $this->moveOne($policyKey, $keys, $mine);
            }
        }));
    }

    private function moveOne(string $policyKey, array $keys, $lines): void
    {
        $policy = $this->policies->row($policyKey);
        $number = (int) $policy->versions()->max('number');

        $dates = $lines->map(fn (PolicySetting $l) => $l->effective_from->toDateString())->unique()->sort()->values();
        foreach ($dates as $date) {
            $starting = $lines->filter(fn (PolicySetting $l) => $l->effective_from->toDateString() === $date)->sortBy('id');

            $version = new PolicyVersion;
            $version->policy_id = $policy->id;
            $version->number = ++$number;
            $version->status = PolicyVersion::ACCEPTED;
            $version->adopted_on = $date;
            $version->adopted_by = 'Taken over from the old settings';
            $version->accepted_on = Carbon::today(config('app.timezone'))->toDateString();
            $version->in_effect_from = $date;
            $version->note = Str::limit($starting->pluck('decision_ref')->unique()->implode('; '), 500, '');
            $version->created_by = $starting->first()->created_by;
            $version->save();

            foreach ($keys as $key) {
                $line = $lines
                    ->filter(fn (PolicySetting $l) => $l->setting_key === $key && $l->effective_from->toDateString() <= $date)
                    ->sort(fn (PolicySetting $a, PolicySetting $b) => [$b->effective_from->toDateString(), $b->id] <=> [$a->effective_from->toDateString(), $a->id])
                    ->first();
                if ($line === null) {
                    continue;
                }

                $setting = new PolicyVersionSetting;
                $setting->policy_version_id = $version->id;
                $setting->setting_key = $key;
                $setting->value = (string) $line->getRawOriginal('value');
                $setting->save();
            }
        }
    }
}
