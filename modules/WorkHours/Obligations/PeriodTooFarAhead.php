<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonInterface;
use Modules\Core\Pages\Format;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The date lies further ahead than periods are worked out, so pages answer 404.
 */
class PeriodTooFarAhead extends NotFoundHttpException
{
    public static function on(CarbonInterface $date, int $months): self
    {
        return new self('There is no work-hours period for '.Format::dateLong($date).': periods are worked out at most '.$months.' months ahead.');
    }
}
