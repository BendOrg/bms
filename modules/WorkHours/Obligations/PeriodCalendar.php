<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Support\BendDate;
use Throwable;

/**
 * Every lookup of a work-hours period. Periods on or before today are stored (minted) when first
 * asked for; later ones are worked out from the version that will be in force, and not stored.
 */
class PeriodCalendar
{
    private readonly PeriodMinter $minter;

    public function __construct(PolicySettings $settings, PolicyRegistry $policies, private readonly RequestMemo $memo)
    {
        $this->minter = new PeriodMinter($settings, $policies);
    }

    /**
     * @throws NoPeriodBefore for a date before the first version of the Work Contributions Policy
     * @throws PeriodTooFarAhead (a 404) for a date more than PeriodMinter::MONTHS_AHEAD months after today
     */
    public function containing(CarbonImmutable|string $date): Period
    {
        $day = $this->day($date);

        // Read once a request: recording one line asks for the same period several times (#208).
        return $this->memo->period($day, fn (): Period => $this->minter->periodFor($day));
    }

    /** The period before, or null for the first period. */
    public function previous(Period $period): ?Period
    {
        try {
            return $this->containing($period->start->subDay());
        } catch (NoPeriodBefore) {
            return null;
        }
    }

    /**
     * The periods to choose from, newest first: every stored one up to the current one, the chosen one, and the one
     * before it. Only that one may be minted, as a link to the period before always did, so opening the page again
     * reaches no further back (#381).
     *
     * @return list<Period>
     */
    public function choices(Period $current, Period $chosen): array
    {
        $periods = [];
        foreach ([...$this->minter->storedFrom($current->start), $chosen, $this->previous($chosen)] as $period) {
            if ($period !== null) {
                $periods[$period->key()] = $period;
            }
        }
        krsort($periods);

        return array_values($periods);
    }

    /**
     * The period picker's choices for a period page: today's period is the current one (#417).
     *
     * @return list<Period>
     */
    public function choicesFor(Period $chosen): array
    {
        return $this->choices($this->containing(CarbonImmutable::now()->startOfDay()), $chosen);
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

        try {
            $period = $this->containing($date);
        } catch (NoPeriodBefore) {
            abort(404);
        }
        if ($period->key() !== $ymd) {
            abort(404);
        }

        return $period;
    }

    private function day(CarbonImmutable|string $date): CarbonImmutable
    {
        return $date instanceof CarbonImmutable
            ? $date->startOfDay()
            : CarbonImmutable::parse($date, BendDate::TIMEZONE)->startOfDay();
    }
}
