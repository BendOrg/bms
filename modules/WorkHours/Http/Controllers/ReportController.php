<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use App\View\PieChart;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\HoursByGroup;
use Modules\WorkHours\Reports\SettingsInForce;
use Modules\WorkHours\Reports\UnapprovedTasks;

/**
 * The General Meeting dashboards for one period. They show on a projector and print, and name nobody.
 */
class ReportController extends Controller
{
    /** The GM reports for the period today is in, for those who may read the reports but not the period pages. */
    public function current(PeriodCalendar $calendar): RedirectResponse
    {
        Gate::authorize('view-wh-reports');

        return redirect()->route('wh.periods.summary', $calendar->containing(CarbonImmutable::now()->startOfDay())->key());
    }

    public function unapproved(string $start, PeriodCalendar $calendar, PolicySettings $settings): View
    {
        Gate::authorize('view-wh-reports');
        $period = $calendar->fromKey($start);
        $rules = WorkHoursRules::forPeriod($period, $settings);
        $report = UnapprovedTasks::for($period);

        $groups = [];
        foreach ($report['tasks'] as $line) {
            $groups[$line['group']][] = $line;
        }

        return view('workhours::reports.unapproved', [
            'period' => $period,
            'settingsInForce' => SettingsInForce::for($rules),
            'total' => $report['total'],
            'taskCount' => count($report['tasks']),
            'groups' => $groups,
        ]);
    }

    public function summary(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings, BilledPeriods $billed): View
    {
        Gate::authorize('view-wh-reports');
        $period = $calendar->fromKey($start);
        $rules = WorkHoursRules::forPeriod($period, $settings);
        $calculator = new ObligationCalculator($rules);
        $overview = $calculator->overview($reader->read($period, $calendar));

        return view('workhours::reports.summary', [
            'period' => $period,
            'settingsInForce' => SettingsInForce::for($rules),
            'billingOn' => $rules->billingOn,
            'totals' => $overview->totals(),
            'billed' => $billed->figures($period, fn (): array => $calculator->shortfall($overview)),
            'lotsShort' => count(array_filter($overview->lots, fn ($line) => $line->short > 0)),
            'groups' => $groups = HoursByGroup::for($period),
            'groupBlocks' => $blocks = HoursByGroup::blocks($groups),
            'groupPie' => PieChart::slices(array_map(
                fn (array $block): array => ['label' => $block['head']['group'], 'value' => $block['head']['total']->toFloat()],
                $blocks,
            )),
        ]);
    }
}
