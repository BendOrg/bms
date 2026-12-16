<?php

namespace Modules\WorkHours\Obligations;

use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;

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
        $owed = $short = $done = Hours::zero();
        $amount = Money::zero();
        $donePerPerson = [];
        foreach ($this->lots as $line) {
            $owed = $owed->plus(Hours::fromFloat($line->owed));
            $short = $short->plus(Hours::fromFloat($line->short));
            $amount = $amount->plus(Money::fromFloat($line->amount));
            foreach ($line->people as $person) {
                $donePerPerson[$person->personId] = ($donePerPerson[$person->personId] ?? Hours::zero())->plus(Hours::fromFloat($person->done));
            }
        }
        foreach ($donePerPerson as $personId => $sum) {
            $done = $done->plus($sum->min(Hours::fromFloat($this->hoursDone[$personId] ?? 0.0)));
        }

        return ['owed' => $owed->toFloat(), 'done' => $done->toFloat(), 'short' => $short->toFloat(), 'amount' => $amount->toFloat()];
    }
}
