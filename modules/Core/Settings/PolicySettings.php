<?php

namespace Modules\Core\Settings;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Modules\Core\Models\PolicySetting;
use UnexpectedValueException;

/**
 * Reads the value in force on a date. The line with the latest effective_from
 * on or before the date wins; insertion order does not matter. There is no
 * default: a missing setting stops with MissingPolicySetting.
 */
class PolicySettings
{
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
        $value = trim($this->get($key, $on));
        if ($value === '') {
            throw new UnexpectedValueException("Policy setting '{$key}' is empty (no limit); read it with get() to check first.");
        }
        if (! is_numeric($value)) {
            throw new UnexpectedValueException("Policy setting '{$key}' is not a number: '{$value}'.");
        }

        return (float) $value;
    }

    public function yes(string $key, CarbonInterface|string|null $on = null): bool
    {
        return match (strtolower(trim($this->get($key, $on)))) {
            'yes' => true,
            'no' => false,
            default => throw new UnexpectedValueException("Policy setting '{$key}' is not yes or no."),
        };
    }

    /**
     * @return list<int>
     */
    public function months(string $key, CarbonInterface|string|null $on = null): array
    {
        $value = trim($this->get($key, $on));
        if ($value === '') {
            return [];
        }

        $months = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            if (! ctype_digit($part) || (int) $part < 1 || (int) $part > 12) {
                throw new UnexpectedValueException("Policy setting '{$key}' is not a list of months 1 to 12: '{$value}'.");
            }
            $months[] = (int) $part;
        }

        return $months;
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
