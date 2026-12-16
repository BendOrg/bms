<?php

namespace Modules\Core\Security;

use RuntimeException;

/**
 * Reads a whole-number security setting from config/bms.php, or with intAt() from any config key (a
 * module's own file, #148). A missing one stops with a clear message instead of quietly becoming 0,
 * which would, for example, allow no time for a code or no tries at all.
 */
final class SecurityConfig
{
    public static function int(string $key): int
    {
        return self::intAt("bms.{$key}");
    }

    /** @param  string  $key  the whole key, such as register.owner_lookups_per_day */
    public static function intAt(string $key): int
    {
        $value = config($key);
        if ($value === null || $value === '') {
            throw new RuntimeException("Config {$key} is missing.");
        }

        return (int) $value;
    }
}
