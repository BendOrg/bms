<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Modules\Core\Settings\PolicySettings;
use Throwable;

/**
 * Finds work-hours periods using the length and starts in force on the date asked about.
 */
class PeriodCalendar
{
    public function __construct(private readonly PolicySettings $settings) {}

    public function containing(CarbonImmutable|string $date): Period
    {
        $date = $this->day($date);
        $on = $date->toDateString();

        $rawMonths = trim($this->settings->get('wh.period_months', $on));
        $starts = $this->settings->months('wh.period_starts', $on);
        sort($starts);

        if (! ctype_digit($rawMonths) || ! $this->tiles((int) $rawMonths, $starts)) {
            throw PeriodSettingsMismatch::for($rawMonths, $starts, $on);
        }

        return Period::containing($date, (int) $rawMonths, $starts);
    }

    public function previous(Period $period): Period
    {
        return $this->containing($period->start->subDay());
    }

    public function next(Period $period): Period
    {
        return $this->containing($period->end->addDay());
    }

    public function fromKey(string $ymd): Period
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
            abort(404);
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $ymd);
        } catch (Throwable) {
            abort(404);
        }
        if ($date === false || $date->toDateString() !== $ymd) {
            abort(404);
        }

        $period = $this->containing($date);
        if ($period->key() !== $ymd) {
            abort(404);
        }

        return $period;
    }

    private function day(CarbonImmutable|string $date): CarbonImmutable
    {
        return $date instanceof CarbonImmutable
            ? $date->startOfDay()
            : CarbonImmutable::parse($date, config('app.timezone'))->startOfDay();
    }

    /**
     * @param  list<int>  $starts  sorted
     */
    private function tiles(int $months, array $starts): bool
    {
        $count = count($starts);
        if ($months < 1 || $count === 0 || 12 % $count !== 0 || intdiv(12, $count) !== $months) {
            return false;
        }
        if (count(array_unique($starts)) !== $count) {
            return false;
        }
        foreach ($starts as $i => $month) {
            $next = $starts[($i + 1) % $count];
            if ((($next - $month + 12 - 1) % 12) + 1 !== $months) {
                return false;
            }
        }

        return true;
    }
}
