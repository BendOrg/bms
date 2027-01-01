<?php

namespace Modules\WorkHours\Reports;

use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;
use Modules\WorkHours\Obligations\LotLine;

/** What one organisation may invoice Bend for hours worked in a period, lot by lot (#467). */
final readonly class PassOnBill
{
    public float $amount;

    /** Null when what is passed on is not for hours worked (wh.org_passon = received). */
    public ?float $hours;

    /** @param  non-empty-list<LotLine>  $lots  the lots something is passed on for, by lot number */
    public function __construct(
        public string $to,
        public array $lots,
    ) {
        $this->amount = Money::sum(array_map(fn (LotLine $l): Money => Money::fromFloat($l->passOn), $lots))->toFloat();
        $this->hours = array_any($lots, fn (LotLine $l): bool => $l->passOnHours === null)
            ? null
            : Hours::sum(array_map(fn (LotLine $l): Hours => Hours::fromFloat((float) $l->passOnHours), $lots))->toFloat();
    }
}
