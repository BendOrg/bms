<?php

namespace Modules\Register\Occupancy;

use UnexpectedValueException;

/**
 * The stays a resident records themselves on My details (a visit or a house-sit at another house): the roles
 * they may record and how far ahead the policy lets one run. Read by the stay form, My details and the
 * setting's definition, so it lives here rather than on a controller (#341).
 */
final class OwnStays
{
    /** The roles a resident may record a stay of their own as. */
    public const ROLES = ['visitor', 'house_sitter', 'other'];

    /** The policy setting: how many whole months ahead such a stay may run. */
    public const SETTING = 'register.stay_max_months';

    /** The policy value as whole months, 1 to 60; anything else, a blank included, throws. */
    public static function maxMonths(string $value): int
    {
        $value = trim($value);
        if (! ctype_digit($value) || (int) $value < 1 || (int) $value > 60) {
            throw new UnexpectedValueException("Policy setting '".self::SETTING."' is not a whole number of months from 1 to 60: '{$value}'.");
        }

        return (int) $value;
    }
}
