<?php

namespace Modules\WorkHours\Obligations;

use Modules\WorkHours\Models\WhPeriod;

/**
 * The start of the latest stored work-hours period, or null when none is stored.
 */
class LatestPeriodStart
{
    public function __invoke(): ?string
    {
        $latest = WhPeriod::query()->max('starts_on');

        return $latest === null ? null : substr((string) $latest, 0, 10);
    }
}
