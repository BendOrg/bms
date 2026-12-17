<?php

namespace Modules\Register\Occupancy;

use Carbon\CarbonInterface;
use Modules\Core\Settings\PolicySettings;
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

    /** The policy setting: what a stay a resident declares themselves counts for before an officer confirms it (#180). */
    public const COUNTS_SETTING = 'register.declared_stays_count';

    /** A declared stay counts from the moment it is declared. */
    public const AT_ONCE = 'at_once';

    /** A declared stay counts only once an officer confirms it. */
    public const ONCE_CONFIRMED = 'once_confirmed';

    public const COUNTS_CHOICES = [self::AT_ONCE, self::ONCE_CONFIRMED];

    /** Whether the policy value lets an unconfirmed declared stay count; anything but the two choices, a blank included, throws. */
    public static function countsAtOnce(string $value): bool
    {
        return match (trim($value)) {
            self::AT_ONCE => true,
            self::ONCE_CONFIRMED => false,
            default => throw new UnexpectedValueException("Policy setting '".self::COUNTS_SETTING."' is not at_once or once_confirmed: '{$value}'. A new version of the BMS Application Policy must say what a stay a resident declares themselves counts for."),
        };
    }

    /**
     * Whether an unconfirmed declared stay counts on the day, read from the version in force then. A missing
     * setting throws MissingPolicySetting, a blank or unknown one UnexpectedValueException. Callers read it
     * only when an unconfirmed declared stay could change their answer.
     */
    public static function declaredCountOn(PolicySettings $settings, CarbonInterface|string $day): bool
    {
        return self::countsAtOnce($settings->get(self::COUNTS_SETTING, $day));
    }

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
