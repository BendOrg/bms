<?php

namespace Modules\WorkHours\Reports;

use Modules\Core\Values\Hours;
use Modules\WorkHours\Obligations\Charges;
use Modules\WorkHours\Obligations\ShortfallLine;

/** Everything one payer is invoiced for a period's work hours, over all their lots (#467). */
final readonly class PayerBill
{
    public float $hours;

    public Charges $charges;

    /** @param  non-empty-list<ShortfallLine>  $lines  by lot number */
    public function __construct(
        public string $payer,
        public array $lines,
    ) {
        $this->hours = Hours::sum(array_map(fn (ShortfallLine $l): Hours => Hours::fromFloat($l->hours), $lines))->toFloat();
        $this->charges = Charges::of($lines);
    }
}
