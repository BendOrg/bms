<?php

namespace Modules\WorkHours\Obligations;

/**
 * The start date of the latest stored work-hours period, or null when none is stored.
 * Task 5 fills this in from the stored periods.
 */
class LatestPeriodStart
{
    public function __invoke(): ?string
    {
        return null;
    }
}
