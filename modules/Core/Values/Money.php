<?php

namespace Modules\Core\Values;

/**
 * An amount of money in whole cents, so sums are exact (#206). Hours::atRate() prices hours, rounding once.
 * Code that shows or stores an amount converts at its edge: fromFloat(), fromString() from a decimal column,
 * toFloat() for a page.
 */
final readonly class Money
{
    private function __construct(public int $cents) {}

    public static function of(int $cents): self
    {
        return new self($cents);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /** Rounds to the cent, half away from zero, as round($value, 2) does. */
    public static function fromFloat(float|int $value): self
    {
        return new self((int) round(round((float) $value, 2) * 100));
    }

    /** Exactly, from a decimal such as a DECIMAL column gives ("12.50"); more than two places stop. */
    public static function fromString(string $value): self
    {
        return new self(Decimal::hundredths($value, 'money'));
    }

    /** @param  iterable<self>  $values */
    public static function sum(iterable $values): self
    {
        $sum = 0;
        foreach ($values as $value) {
            $sum += $value->cents;
        }

        return new self($sum);
    }

    public function plus(self $other): self
    {
        return new self($this->cents + $other->cents);
    }

    public function minus(self $other): self
    {
        return new self($this->cents - $other->cents);
    }

    public function equals(self $other): bool
    {
        return $this->cents === $other->cents;
    }

    public function isPositive(): bool
    {
        return $this->cents > 0;
    }

    public function toFloat(): float
    {
        return $this->cents / 100;
    }
}
