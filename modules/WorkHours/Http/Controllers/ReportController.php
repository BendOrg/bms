<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use App\View\PieChart;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
    public function current(Request $request, PeriodCalendar $calendar): RedirectResponse
    {
        Gate::authorize('view-wh-reports');

        // The summary's period picker sends the period it wants here (#415); without one, today's.
        $chosen = $request->query('period');
        $period = is_string($chosen)
            ? $calendar->fromKey($chosen)
            : $calendar->containing(CarbonImmutable::now()->startOfDay());

        return redirect()->route('wh.periods.summary', $period->key());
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
            'totals' => $overview->totals(),
            'billed' => $billed->figures($period, fn (): array => $calculator->shortfall($overview)),
            'periods' => $calendar->choices($calendar->containing(CarbonImmutable::now()->startOfDay()), $period),
            'groups' => $groups = HoursByGroup::for($period),
            'groupBlocks' => $blocks = HoursByGroup::blocks($groups),
            'groupPie' => PieChart::slices(array_map(
                // Whole hours, as the page shows them, so the shares match the figures beside them.
                fn (array $block): array => ['label' => $block['head']['group'], 'value' => round($block['head']['total']->toFloat(), 0, PHP_ROUND_HALF_UP)],
                $blocks,
            )),
        ]);
    }
}
