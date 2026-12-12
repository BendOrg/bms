<?php

namespace Modules\Core\Settings;

use UnexpectedValueException;

/**
 * The parsing of a stored setting value, shared by every reader of settings.
 */
trait ReadsSettingValues
{
    protected function parseNumber(string $key, string $raw): float
    {
        $value = trim($raw);
        if ($value === '') {
            throw new UnexpectedValueException("Policy setting '{$key}' is empty (no limit); read it with get() to check first.");
        }
        if (! is_numeric($value)) {
            throw new UnexpectedValueException("Policy setting '{$key}' is not a number: '{$value}'.");
        }

        return (float) $value;
    }

    protected function parseYes(string $key, string $raw): bool
    {
        return match (strtolower(trim($raw))) {
            'yes' => true,
            'no' => false,
            default => throw new UnexpectedValueException("Policy setting '{$key}' is not yes or no."),
        };
    }

    /** @return list<int> */
    protected function parseMonths(string $key, string $raw): array
    {
        $value = trim($raw);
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
}
