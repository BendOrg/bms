<?php

namespace Modules\Core\Settings;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Support\BendDate;

/**
 * Reads the value in force on a date, from the accepted version of the setting's
 * policy with the latest "in effect from" on or before the date. There is no
 * default: a missing setting stops with MissingPolicySetting.
 *
 * One instance serves a request (a scoped binding), and it reads each policy's version in force on a date
 * once, with all its values, so a loop over residents or lines does not run a query per item (#172). Any
 * save of a version or a value, and any rolled-back transaction, makes every instance read afresh. Reading
 * never writes: a policy with no row yet simply has no version in force.
 */
class PolicySettings
{
    use ReadsSettingValues;

    /** Raised by forget(); an instance whose memo was filled under an older generation starts again. */
    private static int $generation = 0;

    private int $memoGeneration = -1;

    /** @var array<string, array{version: ?PolicyVersion, values: array<string, string>}> by "policy|date" */
    private array $inForce = [];

    /** @var array<string, ?string> by policy key */
    private array $firstFrom = [];

    public function __construct(private readonly SettingRegistry $registry) {}

    /** Every instance reads the database again on its next call: a version or one of its values changed. */
    public static function forget(): void
    {
        self::$generation++;
    }

    /** Changes whenever forget() is called; a module's own memo of what it read from the settings starts again then. */
    public static function generation(): int
    {
        return self::$generation;
    }

    public function get(string $key, CarbonInterface|string|null $on = null): string
    {
        $policyKey = $this->registry->find($key)->policy;
        $date = $this->dateOf($on);

        return $this->inForce($policyKey, $date)['values'][$key]
            ?? throw MissingPolicySetting::for($key, $date);
    }

    /**
     * The "in effect from" of the first accepted version of the setting's policy, or null when there is none.
     * A record dated before it (a resident who moved in years ago) reads the setting on this date instead.
     */
    public function firstInEffectFrom(string $key): ?string
    {
        $policyKey = $this->registry->find($key)->policy;
        $this->fresh();
        if (! array_key_exists($policyKey, $this->firstFrom)) {
            $first = PolicyVersion::query()
                ->join('policies', 'policies.id', '=', 'policy_versions.policy_id')
                ->where('policies.key', $policyKey)
                ->where('policy_versions.status', PolicyVersion::ACCEPTED)
                ->min('policy_versions.in_effect_from');
            $this->firstFrom[$policyKey] = $first === null ? null : substr((string) $first, 0, 10);
        }

        return $this->firstFrom[$policyKey];
    }

    public function versionInForce(string $policyKey, CarbonInterface|string|null $on = null): ?PolicyVersion
    {
        return $this->inForce($policyKey, $this->dateOf($on))['version'];
    }

    public function number(string $key, CarbonInterface|string|null $on = null): float
    {
        return $this->parseNumber($key, $this->get($key, $on));
    }

    /** A money setting in whole cents, read from its text without a float on the way. */
    public function money(string $key, CarbonInterface|string|null $on = null): int
    {
        return $this->parseMoney($key, $this->get($key, $on));
    }

    public function yes(string $key, CarbonInterface|string|null $on = null): bool
    {
        return $this->parseYes($key, $this->get($key, $on));
    }

    public function months(string $key, CarbonInterface|string|null $on = null): array
    {
        return $this->parseMonths($key, $this->get($key, $on));
    }

    /** @return array{version: ?PolicyVersion, values: array<string, string>} */
    private function inForce(string $policyKey, string $date): array
    {
        $this->fresh();
        $memo = "{$policyKey}|{$date}";
        if (! isset($this->inForce[$memo])) {
            // Read only: a policy with no row has no version, and no row is made here.
            $policy = Policy::query()->where('key', $policyKey)->first();
            $version = $policy === null ? null : PolicyVersion::inForce($policy, $date);
            $version?->setRelation('policy', $policy);
            $this->inForce[$memo] = ['version' => $version, 'values' => $version?->values() ?? []];
        }

        return $this->inForce[$memo];
    }

    private function fresh(): void
    {
        if ($this->memoGeneration !== self::$generation) {
            $this->inForce = [];
            $this->firstFrom = [];
            $this->memoGeneration = self::$generation;
        }
    }

    private function dateOf(CarbonInterface|string|null $on): string
    {
        $tz = BendDate::TIMEZONE;
        if ($on === null) {
            return Carbon::today($tz)->toDateString();
        }
        if ($on instanceof CarbonInterface) {
            return Carbon::instance($on)->setTimezone($tz)->toDateString();
        }

        return Carbon::parse($on, $tz)->toDateString();
    }
}
