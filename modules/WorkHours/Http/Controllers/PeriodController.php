<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Entries\DoubleCheck;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\PeriodMinter;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\PeriodEntries;
use Modules\WorkHours\Reports\PeriodTasks;
use Modules\WorkHours\Reports\UnapprovedTasks;

/**
 * The Treasurer's and Bookkeeper's pages for one period: the overview per lot, the shortfall list and a task's entries.
 */
class PeriodController extends Controller
{
    public function current(PeriodCalendar $calendar): RedirectResponse
    {
        Gate::authorize('view-wh-periods');

        return redirect()->route('wh.periods.show', $calendar->containing(CarbonImmutable::now()->startOfDay())->key());
    }

    /** The period picker's target: opens the chosen period on the page it names. That page checks its own ability. */
    public function go(Request $request, PeriodCalendar $calendar): RedirectResponse
    {
        $pages = ['overview' => 'wh.periods.show', 'summary' => 'wh.periods.summary', 'tasks' => 'wh.periods.tasks', 'task' => 'wh.periods.task',
            'unapproved' => 'wh.periods.unapproved', 'shortfall' => 'wh.periods.shortfall', 'doubles' => 'wh.periods.doubles',
            'households' => 'wh.periods.households', 'household' => 'wh.periods.household', 'person' => 'wh.periods.person'];
        $to = $request->query('to');
        $chosen = $request->query('period');
        if (! is_string($to) || ! isset($pages[$to]) || ! is_string($chosen)) {
            abort(404);
        }
        $start = $calendar->fromKey($chosen)->key();
        if (! in_array($to, ['task', 'household', 'person'], true)) {
            return redirect()->route($pages[$to], $start);
        }
        // A page about one task, household or person: that stays, the period changes. The page itself checks the
        // ability and that what it is about exists.
        $about = $request->query($to);
        abort_unless(is_string($about) && ctype_digit($about), 404);

        return redirect()->route($pages[$to], [$start, (int) $about]);
    }

    public function overview(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings, DoubleCheck $doubles, BilledPeriods $billed, RegisterReader $register): View
    {
        Gate::authorize('view-wh-periods');
        // The period's entries, read once for the facts, the doubles and the unapproved hours (#208).
        $entries = PeriodEntries::countingOrWorkedIn($calendar->fromKey($start));
        [$period, $rules, $overview, $calculator] = $this->load($start, $calendar, $reader, $settings, $entries);

        return view('workhours::periods.overview', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            // The version the period runs under; for one not started yet, the one that will be in force on its start.
            'version' => $period->versionId !== null
                ? PolicyVersion::query()->find($period->versionId)
                : $settings->versionInForce(PeriodMinter::POLICY, $period->start),
            'billingOn' => $rules->billingOn,
            'overview' => $overview,
            'householdLabels' => $register->householdLabels($overview->householdsToName()),
            'totals' => $overview->totals(),
            'billed' => $billed->figures($period, fn (): array => $calculator->shortfall($overview)),
            'doublesWaiting' => count($doubles->waiting($period, $entries)),
            // Why somebody is exempt is for those who may see exemptions; the others read that they are (#440).
            'seesDecisions' => Gate::allows('view-exemptions'),
            'unapprovedTotal' => Gate::allows('view-wh-reports') ? UnapprovedTasks::for($period, $entries)['total'] : 0.0,
        ]);
    }

    public function shortfall(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings, BilledPeriods $billed): View
    {
        Gate::authorize('view-wh-periods');
        [$period, $rules, $overview, $calculator] = $this->load($start, $calendar, $reader, $settings);

        $lines = $calculator->shortfall($overview);
        $figures = $billed->figures($period, fn (): array => $lines);

        return view('workhours::periods.shortfall', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            'billingOn' => $rules->billingOn,
            'lines' => $lines,
            'hours' => Hours::sum(array_map(fn ($line) => Hours::fromFloat($line->hours), $lines))->toFloat(),
            'amount' => Money::sum(array_map(fn ($line) => Money::fromFloat($line->amount), $lines))->toFloat(),
            'bill' => $figures?->bill,
            // Figures only, payer by id: a name or a description reworded is no change (#331).
            'billChanged' => $figures?->changed() ?? false,
            'mayBill' => Gate::allows('bill-wh-periods'),
            'ended' => CarbonImmutable::now()->startOfDay() > $period->end,
        ]);
    }

    /** Every task the period's hours were done on, each with its total. */
    public function tasks(string $start, PeriodCalendar $calendar): View
    {
        Gate::authorize('view-wh-periods');
        $period = $calendar->fromKey($start);

        return view('workhours::periods.tasks', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            'heads' => PeriodTasks::for($period),
        ]);
    }

    /** One task's entries that count in the period, withdrawn ones struck through: the staff's way behind the GM reports. */
    public function task(string $start, Task $task, PeriodCalendar $calendar, BilledPeriods $billed): View
    {
        Gate::authorize('view-wh-periods');
        $period = $calendar->fromKey($start);
        // A job-board claim stays on its job (MoveEntry).
        $mayMoveEntries = Gate::allows('move-wh-entries') && $task->counts() && ! $task->is_board;
        $isBilled = $mayMoveEntries && $billed->current($period) !== null;

        return view('workhours::periods.task', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            'mayMove' => $mayMoveEntries && ! $isBilled,
            'isBilled' => $isBilled,
            'task' => $task->load('project.group.parent'),
            // The way back opens the group the task is listed under (#458).
            'headId' => PeriodTasks::headOf($task->project->group)->id,
            'entries' => PeriodEntries::countsIn(Entry::query(), $period)
                ->where('task_id', $task->id)
                ->with(['worker', 'creditTo', 'paperSheet'])
                ->orderBy('work_date')
                ->orderBy('id')
                ->get()
                ->each(fn (Entry $entry) => $entry->setRelation('task', $task)),
        ]);
    }

    /** @param  ?Collection<int, Entry>  $entries  the period's entries, when read already */
    private function load(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings, ?Collection $entries = null): array
    {
        $period = $calendar->fromKey($start);
        $rules = WorkHoursRules::forPeriod($period, $settings);
        $calculator = new ObligationCalculator($rules);

        return [$period, $rules, $calculator->overview($reader->read($period, $calendar, $entries)), $calculator];
    }
}
