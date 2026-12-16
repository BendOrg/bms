<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;

/**
 * A work-hours period: a stretch of whole months that work hours are counted over. A stored
 * (minted) one carries its id and the id of the Work Contributions Policy version it runs under;
 * one not started yet has neither. PeriodCalendar finds periods and the one before or after.
 */
final readonly class Period
{
    public function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public ?int $id = null,
        public ?int $versionId = null,
    ) {}

    public function isStored(): bool
    {
        return $this->id !== null;
    }

    /**
     * @param  list<int>  $starts  months a period starts in
     */
    public static function containing(CarbonImmutable $date, int $months, array $starts): self
    {
        sort($starts);
        $month = (int) $date->month;

        $startMonth = null;
        foreach ($starts as $candidate) {
            if ($candidate <= $month) {
                $startMonth = $candidate;
            }
        }
        $year = (int) $date->year;
        if ($startMonth === null) {
            $startMonth = $starts[count($starts) - 1];
            $year--;
        }

        $start = CarbonImmutable::create($year, $startMonth, 1)->startOfDay();
        $end = $start->addMonthsNoOverflow($months)->subDay()->startOfDay();

        return new self($start, $end);
    }

    /** Days in the period, counting both ends. */
    public function days(): int
    {
        return (int) $this->start->diffInDays($this->end) + 1;
    }

    public function contains(CarbonImmutable $date): bool
    {
        $day = $date->startOfDay();

        return $day >= $this->start && $day <= $this->end;
    }

    public function label(): string
    {
        return $this->start->format('M Y').' – '.$this->end->format('M Y');
    }

    public function key(): string
    {
        return $this->start->toDateString();
    }
}
