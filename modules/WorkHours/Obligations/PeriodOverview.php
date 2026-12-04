<?php

namespace Modules\WorkHours\Obligations;

/**
 * Every lot's line for one period.
 */
final readonly class PeriodOverview
{
    /**
     * @param  list<LotLine>  $lots
     * @param  array<int, float>  $hoursDone  counted hours credited per person id in the period
     */
    public function __construct(
        public Period $period,
        public array $lots,
        public array $hoursDone,
    ) {}

    /**
     * Sums over the lots. Done counts each person's credited hours once, though a line may
     * show the same hours again (an owner's spare hours on their vacant lot).
     *
     * @return array{owed: float, done: float, short: float, amount: float}
     */
    public function totals(): array
    {
        $totals = ['owed' => 0.0, 'done' => 0.0, 'short' => 0.0, 'amount' => 0.0];
        $donePerPerson = [];
        foreach ($this->lots as $line) {
            $totals['owed'] += $line->owed;
            $totals['short'] += $line->short;
            $totals['amount'] += $line->amount;
            foreach ($line->people as $person) {
                $donePerPerson[$person->personId] = ($donePerPerson[$person->personId] ?? 0.0) + $person->done;
            }
        }
        foreach ($donePerPerson as $personId => $done) {
            $totals['done'] += min($done, $this->hoursDone[$personId] ?? 0.0);
        }

        return array_map(fn (float $sum): float => round($sum, 2), $totals);
    }
}
