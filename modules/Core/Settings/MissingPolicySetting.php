<?php

namespace Modules\Core\Settings;

use RuntimeException;

class MissingPolicySetting extends RuntimeException
{
    public static function for(string $key, string $date): self
    {
        return new self("No policy setting '{$key}' in force on {$date}. Add it under Policy settings.");
    }
}
