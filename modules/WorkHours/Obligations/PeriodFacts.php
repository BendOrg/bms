<?php

namespace Modules\WorkHours\Obligations;

use Modules\WorkHours\Obligations\Facts\ExemptionFact;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\Facts\OwnershipFact;
use Modules\WorkHours\Obligations\Facts\PersonFact;
use Modules\WorkHours\Obligations\Facts\StayFact;

/**
 * Plain data for one period, everything the calculator needs.
 */
final readonly class PeriodFacts
{
    /**
     * @param  array<int, LotFact>  $lots  by lot id
     * @param  array<int, PersonFact>  $people  by person id
     * @param  list<StayFact>  $stays
     * @param  list<OwnershipFact>  $ownerships
     * @param  list<ExemptionFact>  $exemptions
     * @param  array<int, float>  $hoursDone  counted hours credited per person id in the period
     */
    public function __construct(
        public Period $period,
        public array $lots,
        public array $people,
        public array $stays,
        public array $ownerships,
        public array $exemptions,
        public array $hoursDone,
    ) {}
}
