<?php

namespace Modules\Register\Reports;

use Carbon\CarbonImmutable;
use Modules\Register\Models\Occupancy;

/** One move-in or move-out on the Comings and goings report, as it was recorded. */
final readonly class Movement
{
    /**
     * @param  'in'|'out'  $direction
     * @param  'officer'|'owner'|'resident'|'system'  $as
     */
    public function __construct(
        public CarbonImmutable $recordedAt,
        public Occupancy $stay,
        public string $direction,
        public CarbonImmutable $date,
        public string $by,
        public string $as,
    ) {}
}
