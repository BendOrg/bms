<?php

namespace Modules\WorkHours\Obligations;

use RuntimeException;

class PeriodSettingsMismatch extends RuntimeException
{
    /**
     * @param  list<int>  $starts
     */
    public static function for(string $months, array $starts, string $date): self
    {
        return new self("The policy settings 'wh.period_months' ({$months}) and 'wh.period_starts' (".implode(',', $starts).") in force on {$date} do not fit together: the starts must be evenly spaced and the length must match the spacing. Fix them with a new version of the Work Contributions Policy, under Policies.");
    }
}
