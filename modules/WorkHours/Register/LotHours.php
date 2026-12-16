<?php

namespace Modules\WorkHours\Register;

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Reports\HouseholdFigures;
use Modules\WorkHours\Reports\HouseholdHours;
use UnexpectedValueException;

/**
 * This period's hours on one lot, as the lot page shows them: each household the viewer may see, and the vacant
 * share apart. Worked out once per request and lot, however many places on the page show a part.
 */
class LotHours
{
    /** @return array{period: ?Period, households: array<int, HouseholdFigures>, vacant: ?HouseholdFigures} */
    public static function for(int $lotId, Contact $viewer): array
    {
        $key = "workhours.lot-hours.{$lotId}.{$viewer->id}";
        $request = request();
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, self::read($lotId, $viewer));
        }

        return $request->attributes->get($key);
    }

    /** @return array{period: ?Period, households: array<int, HouseholdFigures>, vacant: ?HouseholdFigures} */
    private static function read(int $lotId, Contact $viewer): array
    {
        $none = ['period' => null, 'households' => [], 'vacant' => null];
        // A missing setting or no period yet leaves them out; so does a malformed setting (empty or not a number).
        try {
            $period = app(PeriodCalendar::class)->containing(CarbonImmutable::parse(now()->timezone('Australia/Sydney')->toDateString()));
            $out = ['period' => $period, 'households' => [], 'vacant' => null];
            foreach (app(HouseholdHours::class)->for($period, $viewer, $lotId) as $figure) {
                if ($figure->householdId === null) {
                    $out['vacant'] = $figure;
                } else {
                    $out['households'][$figure->householdId] = $figure;
                }
            }

            return $out;
        } catch (MissingPolicySetting|NoPeriodBefore|UnexpectedValueException $e) {
            // Left out of the page, but a malformed setting still reaches the log.
            if ($e instanceof UnexpectedValueException) {
                report($e);
            }

            return $none;
        }
    }
}
