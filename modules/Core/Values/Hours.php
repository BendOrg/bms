<?php

namespace Modules\Core\Values;

/**
 * A number of hours in whole hundredths, so sums and differences are exact (#206). A share of hours
 * (a part of a period, say) and a price at a rate are rounded once, half away from zero, to the
 * hundredth or the cent. Code that shows hours or stores them converts at its edge: fromFloat(),
 * fromString() from a decimal column, toFloat() for a page.
 */
final readonly class Hours
{
    private function __construct(public int $hundredths) {}

    public static function of(int $hundredths): self
    {
        return new self($hundredths);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /** Rounds to the hundredth, half away from zero, as round($value, 2) does. */
    public static function fromFloat(float|int $value): self
    {
        return new self((int) round(round((float) $value, 2) * 100));
    }

    /** Exactly, from a decimal such as a DECIMAL column gives ("12.50"); more than two places stop. */
    public static function fromString(string $value): self
    {
        return new self(Decimal::hundredths($value, 'hours'));
    }

    /** @param  iterable<self>  $values */
    public static function sum(iterable $values): self
    {
        $sum = 0;
        foreach ($values as $value) {
            $sum += $value->hundredths;
        }

        return new self($sum);
    }

    public function plus(self $other): self
    {
        return new self($this->hundredths + $other->hundredths);
    }

    public function minus(self $other): self
    {
        return new self($this->hundredths - $other->hundredths);
    }

    public function times(int $factor): self
    {
        return new self($this->hundredths * $factor);
    }

    /** These hours × $numerator ÷ $denominator, rounded once to the hundredth. */
    public function share(int $numerator, int $denominator): self
    {
        return new self(Decimal::divide($this->hundredths * $numerator, $denominator));
    }

    /** The price of these hours at a rate per hour, rounded once to the cent. */
    public function atRate(Money $perHour): Money
    {
        return Money::of(Decimal::divide($this->hundredths * $perHour->cents, 100));
    }

    /** Never below zero. */
    public function atLeastZero(): self
    {
        return $this->hundredths < 0 ? new self(0) : $this;
    }

    public function min(self $other): self
    {
        return $other->hundredths < $this->hundredths ? $other : $this;
    }

    public function max(self $other): self
    {
        return $other->hundredths > $this->hundredths ? $other : $this;
    }

    public function compare(self $other): int
    {
        return $this->hundredths <=> $other->hundredths;
    }

    public function equals(self $other): bool
    {
        return $this->hundredths === $other->hundredths;
    }

    public function greaterThan(self $other): bool
    {
        return $this->hundredths > $other->hundredths;
    }

    public function isPositive(): bool
    {
        return $this->hundredths > 0;
    }

    public function isZero(): bool
    {
        return $this->hundredths === 0;
    }

    public function toFloat(): float
    {
        return $this->hundredths / 100;
    }
}
