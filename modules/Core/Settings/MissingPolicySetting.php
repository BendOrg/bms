<?php

namespace Modules\Core\Settings;

use RuntimeException;

/**
 * A rule value BMS needs is not in force: no accepted version of its policy covers the date, or the
 * version has no value for it. BMS stops with this message and never falls back to a default; the page
 * shows it with a pointer to Policies (bootstrap/app.php).
 */
class MissingPolicySetting extends RuntimeException
{
    public static function inVersion(string $key, string $policyTitle, int $versionNumber): self
    {
        return new self("The {$policyTitle}, version {$versionNumber}, has no value for '{$key}'.");
    }

    public static function for(string $key, string $date): self
    {
        return new self("No policy setting '{$key}' in force on {$date}. Add it in a version of its policy under Policies.");
    }
}
