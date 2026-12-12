<?php

namespace Modules\Core\Settings;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Modules\Core\Models\PolicySetting;

/**
 * Reads the value in force on a date. The line with the latest effective_from
 * on or before the date wins; insertion order does not matter. There is no
 * default: a missing setting stops with MissingPolicySetting.
 */
class PolicySettings
{
    use ReadsSettingValues;

    public function __construct(private readonly SettingRegistry $registry) {}

    public function get(string $key, CarbonInterface|string|null $on = null): string
    {
        $this->registry->find($key);
        $date = $this->dateOf($on);

        $line = PolicySetting::query()->current()
            ->where('setting_key', $key)
            ->where('effective_from', '<=', $date)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if ($line === null) {
            throw MissingPolicySetting::for($key, $date);
        }

        return (string) $line->getRawOriginal('value');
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
