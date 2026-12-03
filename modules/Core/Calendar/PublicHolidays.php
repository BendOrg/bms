<?php

namespace Modules\Core\Calendar;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Modules\Core\Models\PublicHoliday;

/**
 * Business-day arithmetic over the public holidays held as data. Days are
 * compared by calendar date only, as given (the app timezone is Bend local time).
 */
class PublicHolidays
{
    public function isHoliday(CarbonInterface $day): bool
    {
        return PublicHoliday::query()->current()->whereDate('holiday_date', $day->toDateString())->exists();
    }

    public function isBusinessDay(CarbonInterface $day): bool
    {
        return ! $day->isWeekend() && ! $this->isHoliday($day);
    }

    /**
     * The date $days business days after $from. Zero returns $from unchanged.
     */
    public function addBusinessDays(CarbonInterface $from, int $days): CarbonImmutable
    {
        if ($days < 0) {
            throw new InvalidArgumentException('Business days to add cannot be negative.');
        }

        $date = CarbonImmutable::parse($from->toDateTimeString(), $from->getTimezone());
        if ($days === 0) {
            return $date;
        }

        $holidays = PublicHoliday::query()->current()->get()
            ->mapWithKeys(fn (PublicHoliday $h) => [$h->holiday_date->toDateString() => true]);

        while ($days > 0) {
            $date = $date->addDay();
            if (! $date->isWeekend() && ! $holidays->has($date->toDateString())) {
                $days--;
            }
        }

        return $date;
    }
}
