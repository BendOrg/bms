<?php

namespace Modules\WorkHours\Pages;

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\WorkHours\Obligations\MyHoursFigures;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Reports\HouseholdFigures;
use UnexpectedValueException;

/**
 * The totals above Record time's recent entries (#466): a person's own hours and those of the households they live
 * in, for this period and the one before, as My hours works them out.
 */
final class RecordTotals
{
    public function __construct(private readonly PeriodCalendar $calendar, private readonly MyHoursFigures $figures) {}

    /** @return list<array{period: Period, title: string, owed: float, done: float, households: list<HouseholdFigures>}> */
    public function for(Contact $person, CarbonImmutable $today): array
    {
        $current = $this->calendar->containing($today);
        $totals = [];
        foreach (['This period' => $current, 'Last period' => $this->calendar->previous($current)] as $title => $period) {
            if ($period === null) {
                continue;
            }
            try {
                $figures = $this->figures->for($person, $period);
            } catch (MissingPolicySetting|NoPeriodBefore|UnexpectedValueException $e) {
                // Left out of the page, but a malformed setting still reaches the log.
                if ($e instanceof UnexpectedValueException) {
                    report($e);
                }

                continue;
            }
            $totals[] = [
                'period' => $period,
                'title' => $title,
                'owed' => $figures['owed']->hours,
                'done' => $figures['done'],
                // An owner sees the totals of every household on their lot; here, only the ones they live in.
                'households' => array_values(array_filter($figures['households'], fn (HouseholdFigures $household): bool => $household->people !== null)),
            ];
        }

        return $totals;
    }
}
