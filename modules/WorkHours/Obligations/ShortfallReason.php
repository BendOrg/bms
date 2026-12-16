<?php

namespace Modules\WorkHours\Obligations;

/**
 * What a shortfall line bills for, structured; ObligationWords::shortfall() writes the description
 * that goes on the invoice (#205).
 */
final readonly class ShortfallReason
{
    /**
     * @param  list<BilledPart>  $parts  whose hours, when they are listed
     * @param  ?int  $households  the organisation's households, for ShortfallKind::AllHoursOwed
     */
    public function __construct(
        public ShortfallKind $kind,
        public string $periodLabel,
        public array $parts = [],
        public ?int $households = null,
    ) {}
}
