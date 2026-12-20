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
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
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
use Modules\WorkHours\Tasks\ProjectLists;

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
        $pages = ['overview' => 'wh.periods.show', 'summary' => 'wh.periods.summary', 'tasks' => 'wh.periods.tasks'];
        $to = $request->query('to');
        $chosen = $request->query('period');
        if (! is_string($to) || ! isset($pages[$to]) || ! is_string($chosen)) {
            abort(404);
        }

        return redirect()->route($pages[$to], $calendar->fromKey($chosen)->key());
    }

    public function overview(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings, DoubleCheck $doubles, BilledPeriods $billed): View
    {
        Gate::authorize('view-wh-periods');
        // The period's entries, read once for the facts, the doubles and the unapproved hours (#208).
        $entries = PeriodEntries::countingOrWorkedIn($calendar->fromKey($start));
        [$period, $rules, $overview, $calculator] = $this->load($start, $calendar, $reader, $settings, $entries);

        return view('workhours::periods.overview', [
            'period' => $period,
            'periods' => $calendar->choices($calendar->containing(CarbonImmutable::now()->startOfDay()), $period),
            // The version the period runs under; for one not started yet, the one that will be in force on its start.
            'version' => $period->versionId !== null
                ? PolicyVersion::query()->find($period->versionId)
                : $settings->versionInForce(PeriodMinter::POLICY, $period->start),
            'billingOn' => $rules->billingOn,
            'overview' => $overview,
            'totals' => $overview->totals(),
            'billed' => $billed->figures($period, fn (): array => $calculator->shortfall($overview)),
            'doublesWaiting' => count($doubles->waiting($period, $entries)),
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
            'periods' => $calendar->choices($calendar->containing(CarbonImmutable::now()->startOfDay()), $period),
            'heads' => PeriodTasks::for($period),
        ]);
    }

    /** One task's entries that count in the period, withdrawn ones struck through: the staff's way behind the GM reports. */
    public function task(string $start, Task $task, PeriodCalendar $calendar, Groups $groups): View
    {
        Gate::authorize('view-wh-periods');
        $period = $calendar->fromKey($start);
        $mayMove = Gate::allows('move-wh-entries');

        return view('workhours::periods.task', [
            'period' => $period,
            'mayMove' => $mayMove,
            'targets' => $mayMove ? $this->moveTargets($groups) : [],
            'task' => $task->load('project.group.parent'),
            'entries' => PeriodEntries::countsIn(Entry::query(), $period)
                ->where('task_id', $task->id)
                ->with(['worker', 'creditTo', 'paperSheet'])
                ->orderBy('work_date')
                ->orderBy('id')
                ->get(),
        ]);
    }

    /**
     * The tasks an entry may move to, as the Record time list shows them: per group (the committee left out),
     * every open task as "group › project › task" (#417).
     *
     * @return list<array{label: string, tasks: list<array{id: int, text: string}>}>
     */
    private function moveTargets(Groups $groups): array
    {
        $shown = $groups->currentInTreeOrder();
        $projects = ProjectLists::open($shown);
        $allowed = Task::query()->moveTarget()->whereIn('id', $projects->flatten(1)->flatMap(fn ($project) => $project->tasks->pluck('id')))->pluck('id')->all();
        $targets = [];
        foreach ($shown->reject(fn (Group $group) => $group->isCommittee()) as $group) {
            $tasks = [];
            foreach ($projects->get($group->id, collect()) as $project) {
                foreach ($project->tasks->whereIn('id', $allowed) as $open) {
                    $tasks[] = ['id' => $open->id, 'text' => $group->label().' › '.$project->name.' › '.$open->name];
                }
            }
            if ($tasks !== []) {
                $targets[] = ['label' => $group->label(), 'tasks' => $tasks];
            }
        }

        return $targets;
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
