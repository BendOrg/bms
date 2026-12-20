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
     * @param  list<int>  $householdDays  for ShortfallKind::AllHoursOwed: the days lived in, one per household someone lived in, most first (#202)
     * @param  ?int  $periodDays  for ShortfallKind::AllHoursOwed: the days in the period
     * @param  list<string>  $lotNos  for ShortfallKind::PooledShort: the lots pooled together, by lot id (#411)
     */
    public function __construct(
        public ShortfallKind $kind,
        public string $periodLabel,
        public array $parts = [],
        public array $householdDays = [],
        public ?int $periodDays = null,
        public array $lotNos = [],
    ) {}
}
