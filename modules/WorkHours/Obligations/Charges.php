<?php

namespace Modules\WorkHours\Obligations;

use Modules\Core\Pages\Format;
use Modules\Core\Values\Money;
use Modules\WorkHours\Models\PeriodBillLine;

/**
 * What bills come to, the dollars apart from the alternative currency. An amount charged in the alternative
 * currency is written with * instead of $ wherever a bill is shown, so nobody takes it for dollars (#467).
 */
final readonly class Charges
{
    private function __construct(
        public Money $dollars,
        public Money $alternative,
        /** The alternative currency's name, when something is charged in it. */
        public ?string $alternativeName,
    ) {}

    /** @param  iterable<ShortfallLine|PeriodBillLine>  $lines  the period's lines, live or as billed */
    public static function of(iterable $lines): self
    {
        $dollars = $alternative = Money::zero();
        $name = null;
        foreach ($lines as $line) {
            $amount = Money::fromFloat($line->amount);
            if (ObligationWords::isAlternative($line->currency)) {
                $alternative = $alternative->plus($amount);
                $name = $line->currency;
            } else {
                $dollars = $dollars->plus($amount);
            }
        }

        return new self($dollars, $alternative, $name);
    }

    /** One amount in the currency with these words: "$600.00", or "*600.00" in the alternative currency. */
    public static function amount(Money|float $amount, ?string $currency): string
    {
        $money = (string) Format::money($amount);

        return ObligationWords::isAlternative($currency) ? str_replace('$', '*', $money) : $money;
    }

    /** "$1,200.00", "*600.00" or, with some of each, "$1,200.00 + *600.00". */
    public function words(): string
    {
        return implode(' + ', $this->parts());
    }

    /** @return non-empty-list<string> the same, one amount for each currency */
    public function parts(): array
    {
        $dollars = (string) Format::money($this->dollars);
        if (! $this->alternative->isPositive()) {
            return [$dollars];
        }
        $alternative = self::amount($this->alternative, $this->alternativeName);

        return $this->dollars->isPositive() ? [$dollars, $alternative] : [$alternative];
    }
}
