<?php

namespace Modules\Core\Settings;

use RuntimeException;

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
