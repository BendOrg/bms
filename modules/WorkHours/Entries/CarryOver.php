<?php

namespace Modules\WorkHours\Entries;

use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use UnexpectedValueException;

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
            'everyone' => true,
            'none' => false,
            'vacant_nonresident' => $this->ownsVacantLotAwayFrom($personId, $worked, $rules),
            default => throw new UnexpectedValueException("Unknown value '{$rules->carryOver}' for the policy setting 'wh.carry_over'."),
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
     * The person personally owns a lot with days in the period when nobody who owes hours lived
     * there, and has no stay of their own on that lot in the period.
     */
    private function ownsVacantLotAwayFrom(int $personId, Period $worked, WorkHoursRules $rules): bool
    {
        $facts = $this->reader->read($worked, new PeriodCalendar($this->settings));
        $calculator = new ObligationCalculator($rules);

        foreach ($facts->ownerships as $ownership) {
            if ($ownership->contactId !== $personId || $ownership->isOrganisation || $calculator->vacantDays($facts, $ownership->lotId) === 0) {
                continue;
            }
            $stays = array_filter($facts->stays, fn ($stay): bool => $stay->personId === $personId && $stay->lotId === $ownership->lotId);
            if ($stays === []) {
                return true;
            }
        }

        return false;
    }
}
