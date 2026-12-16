<?php

namespace Modules\Core\Values;

use UnexpectedValueException;

/**
 * Whole-number arithmetic shared by Hours and Money.
 *
 * @internal
 */
final class Decimal
{
    /** $dividend ÷ $divisor rounded half away from zero; the divisor is positive. */
    public static function divide(int $dividend, int $divisor): int
    {
        if ($divisor <= 0) {
            throw new UnexpectedValueException('Cannot divide by zero or a negative number.');
        }
        $quotient = intdiv(2 * abs($dividend) + $divisor, 2 * $divisor);

        return $dividend < 0 ? -$quotient : $quotient;
    }

    /** Whole hundredths of a decimal written with at most two places: "12", "12.5", "-0.25". */
    public static function hundredths(string $value, string $what): int
    {
        $value = trim($value);
        if (preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $value, $m) !== 1) {
            throw new UnexpectedValueException("Not an amount of {$what} with at most two decimals: '{$value}'.");
        }
        $whole = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');

        return $m[1] === '-' ? -$whole : $whole;
    }
}
