<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Closure;
use Modules\Core\Settings\PolicySettings;

/**
 * The work-hours periods and their rules, each read once a request (#208). One instance serves a request
 * (a scoped binding, like PolicySettings). It starts again whenever the settings' memo does (a version saved,
 * a transaction rolled back, which also takes back any period minted in it) and when the day changes, since
 * which periods are stored and which are worked out ahead depends on today.
 */
final class RequestMemo
{
    private int $generation = -1;

    private string $today = '';

    /** @var list<Period> */
    private array $periods = [];

    /** @var array<string, WorkHoursRules> by the version id, or the start of a period not stored yet */
    private array $rules = [];

    /** @param  Closure(): Period  $find */
    public function period(CarbonImmutable $day, Closure $find): Period
    {
        $this->fresh();
        foreach ($this->periods as $period) {
            if ($day >= $period->start && $day <= $period->end) {
                return $period;
            }
        }

        return $this->periods[] = $find();
    }

    /** @param  Closure(): WorkHoursRules  $read */
    public function rules(Period $period, Closure $read): WorkHoursRules
    {
        $this->fresh();
        $key = $period->versionId !== null ? 'version '.$period->versionId : 'from '.$period->start->toDateString();

        return $this->rules[$key] ??= $read();
    }

    private function fresh(): void
    {
        $today = CarbonImmutable::today(config('app.timezone'))->toDateString();
        if ($this->generation !== PolicySettings::generation() || $this->today !== $today) {
            $this->periods = [];
            $this->rules = [];
            $this->generation = PolicySettings::generation();
            $this->today = $today;
        }
    }
}
