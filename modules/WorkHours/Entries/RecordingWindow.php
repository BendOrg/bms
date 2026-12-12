<?php

namespace Modules\WorkHours\Entries;

use Carbon\CarbonImmutable;
use Closure;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;

/**
 * The dates hours can be recorded for: from the start of the previous period while
 * today is within its cut-off (an empty cut-off keeps it open), otherwise from the
 * start of the current period, and never after today.
 */
final class RecordingWindow
{
    /** @var array<string, CarbonImmutable> the earliest date, by the day asked about */
    private array $earliest = [];

    /**
     * @param  Closure(CarbonImmutable): Period  $periodOf  the period a day falls in
     * @param  Closure(Period): WorkHoursRules  $rulesFor  the rules in force for a period
     */
    public function __construct(
        private readonly Closure $periodOf,
        private readonly Closure $rulesFor,
    ) {}

    public static function fromSettings(PolicySettings $settings): self
    {
        $calendar = new PeriodCalendar($settings);

        return new self(
            fn (CarbonImmutable $day): Period => $calendar->containing($day),
            fn (Period $period): WorkHoursRules => WorkHoursRules::forPeriod($period, $settings),
        );
    }

    public function earliest(CarbonImmutable $today): CarbonImmutable
    {
        $today = $today->startOfDay();

        return $this->earliest[$today->toDateString()] ??= $this->earliestFor($today);
    }

    private function earliestFor(CarbonImmutable $today): CarbonImmutable
    {
        $current = ($this->periodOf)($today);
        try {
            $previous = ($this->periodOf)($current->start->subDay());
        } catch (NoPeriodBefore) {
            // The first period: nothing before it is open.
            return $current->start;
        }
        $cutoffDays = ($this->rulesFor)($previous)->cutoffDays;

        if ($cutoffDays === null || $today <= $previous->end->addDays($cutoffDays)) {
            return $previous->start;
        }

        return $current->start;
    }

    public function allows(CarbonImmutable $date, CarbonImmutable $today): bool
    {
        $day = $date->startOfDay();

        return $day >= $this->earliest($today) && $day <= $today->startOfDay();
    }
}
