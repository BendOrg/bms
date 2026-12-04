<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Entries\DoubleCheck;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\UnapprovedTasks;

/**
 * The Treasurer's and Bookkeeper's pages for one period: the overview per lot and the shortfall list.
 */
class PeriodController extends Controller
{
    public function current(PeriodCalendar $calendar)
    {
        Gate::authorize('view-wh-periods');

        return redirect('/work-hours/periods/'.$calendar->containing(CarbonImmutable::now()->startOfDay())->key());
    }

    public function overview(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings, DoubleCheck $doubles)
    {
        Gate::authorize('view-wh-periods');
        [$period, $rules, $overview, $calculator] = $this->load($start, $calendar, $reader, $settings);

        return view('workhours::periods.overview', [
            'period' => $period,
            'previous' => $calendar->previous($period),
            'next' => $calendar->next($period),
            'billingOn' => $rules->billingOn,
            'overview' => $overview,
            'totals' => $overview->totals(),
            'doublesWaiting' => count($doubles->waiting($period)),
            'unapprovedTotal' => Gate::allows('view-wh-reports') ? UnapprovedTasks::for($period)['total'] : 0.0,
        ]);
    }

    public function shortfall(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings)
    {
        Gate::authorize('view-wh-periods');
        [$period, $rules, $overview, $calculator] = $this->load($start, $calendar, $reader, $settings);

        $lines = $calculator->shortfall($overview);

        return view('workhours::periods.shortfall', [
            'period' => $period,
            'billingOn' => $rules->billingOn,
            'lines' => $lines,
            'hours' => round(array_sum(array_map(fn ($line) => $line->hours, $lines)), 2),
            'amount' => round(array_sum(array_map(fn ($line) => $line->amount, $lines)), 2),
        ]);
    }

    private function load(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings): array
    {
        $period = $calendar->fromKey($start);
        $rules = WorkHoursRules::forPeriod($period, $settings);
        $calculator = new ObligationCalculator($rules);

        return [$period, $rules, $calculator->overview($reader->read($period, $calendar)), $calculator];
    }
}
