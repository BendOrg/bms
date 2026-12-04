<?php

namespace Modules\WorkHours\Obligations;

/**
 * Every lot's line for one period.
 */
final readonly class PeriodOverview
{
    /**
     * @param  list<LotLine>  $lots
     */
    public function __construct(
        public Period $period,
        public array $lots,
    ) {}

    /**
     * @return array{owed: float, done: float, short: float, amount: float}
     */
    public function totals(): array
    {
        $totals = ['owed' => 0.0, 'done' => 0.0, 'short' => 0.0, 'amount' => 0.0];
        foreach ($this->lots as $line) {
            $totals['owed'] += $line->owed;
            $totals['done'] += $line->done;
            $totals['short'] += $line->short;
            $totals['amount'] += $line->amount;
        }

        return array_map(fn (float $sum): float => round($sum, 2), $totals);
    }
}
