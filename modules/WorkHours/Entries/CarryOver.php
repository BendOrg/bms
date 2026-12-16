<?php

namespace Modules\WorkHours\Entries;

use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Obligations\CarryOverRule;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;

/**
 * Who may count hours they worked in the previous or next period instead of the one they
 * were worked in, as the policy setting "carry over" says.
 */
class CarryOver
{
    public function __construct(
        private readonly PolicySettings $settings,
        private readonly PeriodFactsReader $reader,
    ) {}

    /**
     * Whether the person may move hours worked in $worked to another period.
     */
    public function allowed(int $personId, Period $worked): bool
    {
        $rules = WorkHoursRules::forPeriod($worked, $this->settings);

        return match ($rules->carryOver) {
            CarryOverRule::Everyone => true,
            CarryOverRule::None => false,
            CarryOverRule::VacantNonresident => $this->ownsVacantLotAwayFrom($personId, $worked, $rules),
        };
    }

    /**
     * The periods hours worked in $worked may be counted in: the previous (none before the
     * first period), this and the next.
     *
     * @return list<Period>
     */
    public function choices(Period $worked): array
    {
        $calendar = new PeriodCalendar($this->settings);

        return array_values(array_filter([$calendar->previous($worked), $worked, $calendar->next($worked)]));
    }

    /**
     * The person owes a lot's vacant-lot hours in the period, by the calculator's own owner rule
     * (an owner on the period's last day, as wh.vacant_lot_owners_owing picks them, #209), and has no
     * stay of their own on that lot in the period.
     */
    private function ownsVacantLotAwayFrom(int $personId, Period $worked, WorkHoursRules $rules): bool
    {
        $facts = $this->reader->read($worked, new PeriodCalendar($this->settings));
        $calculator = new ObligationCalculator($rules);

        foreach ($facts->lots as $lot) {
            if (! $calculator->owesVacantLot($facts, $personId, $lot->id)) {
                continue;
            }
            $stays = array_filter($facts->stays, fn ($stay): bool => $stay->personId === $personId && $stay->lotId === $lot->id);
            if ($stays === []) {
                return true;
            }
        }

        return false;
    }
}
