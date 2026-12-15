<?php

namespace Modules\Core\Security;

use RuntimeException;

/**
 * Reads a whole-number security setting from config/bms.php. A missing one stops with a clear message
 * instead of quietly becoming 0, which would, for example, allow no time for a code or no tries at all.
 */
final class SecurityConfig
{
    public static function int(string $key): int
    {
        $value = config("bms.{$key}");
        if ($value === null || $value === '') {
            throw new RuntimeException("Config bms.{$key} is missing.");
        }

        return (int) $value;
    }
}
