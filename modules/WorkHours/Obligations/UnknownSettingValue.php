<?php

namespace Modules\WorkHours\Obligations;

use Modules\Core\Settings\MissingPolicySetting;

/**
 * A choice setting holds a value BMS does not know (#205). It is a MissingPolicySetting, so the page
 * says which setting to fix under Policies instead of failing with a plain server error.
 */
final class UnknownSettingValue extends MissingPolicySetting
{
    public static function of(string $key, string $value): self
    {
        return new self("Unknown value '{$value}' for the policy setting '{$key}'. Fix it in a version of its policy under Policies.");
    }
}
