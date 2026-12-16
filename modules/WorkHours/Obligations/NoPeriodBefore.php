<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonInterface;
use Modules\Core\Pages\Format;
use RuntimeException;

/**
 * The date lies before the first version of the Work Contributions Policy, so it is in no period.
 */
class NoPeriodBefore extends RuntimeException
{
    public static function on(CarbonInterface $date): self
    {
        return new self('No Work Contributions Policy was in force on '.Format::dateLong($date).'.');
    }
}
