<?php

namespace Modules\Core\Calendar;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Modules\Core\Models\PublicHoliday;

/**
 * Business-day arithmetic over the public holidays held as data. Every input is
 * converted to the app timezone (Bend local time) and compared by calendar date
 * only; inputs are never modified.
 */
class PublicHolidays
{
    public function isHoliday(CarbonInterface $day): bool
    {
        return PublicHoliday::query()->current()->where('holiday_date', $this->local($day)->toDateString())->exists();
    }

    public function isBusinessDay(CarbonInterface $day): bool
    {
        $local = $this->local($day);

        return ! $local->isWeekend() && ! $this->isHoliday($local);
    }

    /**
     * The date $days business days after $from, in the app timezone. Zero
     * returns $from (converted to the app timezone) unchanged otherwise.
     */
    public function addBusinessDays(CarbonInterface $from, int $days): CarbonImmutable
    {
        if ($days < 0) {
            throw new InvalidArgumentException('Business days to add cannot be negative.');
        }

        $date = $this->local($from);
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

    private function local(CarbonInterface $day): CarbonImmutable
    {
        return CarbonImmutable::instance($day)->setTimezone(config('app.timezone'));
    }
}
