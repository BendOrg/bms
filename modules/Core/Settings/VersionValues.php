<?php

namespace Modules\Core\Settings;

use Modules\Core\Models\PolicyVersion;

/**
 * Reads the setting values stored with one policy version.
 */
final class VersionValues
{
    use ReadsSettingValues;

    /** @var array<string, string> */
    private readonly array $values;

    public function __construct(private readonly PolicyVersion $version)
    {
        $this->values = $version->values();
    }

    public function get(string $key): string
    {
        return $this->values[$key]
            ?? throw MissingPolicySetting::inVersion($key, (string) $this->version->policy?->title, (int) $this->version->number);
    }

    public function number(string $key): float
    {
        return $this->parseNumber($key, $this->get($key));
    }

    /** A money setting in whole cents. */
    public function money(string $key): int
    {
        return $this->parseMoney($key, $this->get($key));
    }

    public function yes(string $key): bool
    {
        return $this->parseYes($key, $this->get($key));
    }

    /** @return list<int> */
    public function months(string $key): array
    {
        return $this->parseMonths($key, $this->get($key));
    }
}
