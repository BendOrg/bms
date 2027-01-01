<?php

namespace Modules\WorkHours\Obligations;

/**
 * One household on a lot's line of the period overview, with its people's hours added up (#450).
 */
final readonly class LotHousehold
{
    /**
     * @param  list<PersonLine>  $people
     * @param  float  $missing  the hours the household is short, as the lot's own short counts them
     * @param  float  $over  the hours done over what the household owed, when none is missing
     */
    public function __construct(
        public int $id,
        public string $label,
        public array $people,
        public float $owed,
        public float $done,
        public float $missing,
        public float $over,
    ) {}
}
