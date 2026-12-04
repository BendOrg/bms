<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;

class MyHoursController extends Controller
{
    public function __invoke(Request $request, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings)
    {
        $person = $request->user()->person;
        if ($person === null || $person->withdrawn_at !== null) {
            return view('workhours::my-hours', ['person' => null]);
        }

        $today = CarbonImmutable::now()->startOfDay();
        $current = $calendar->containing($today);
        $requested = $request->query('period');
        $period = is_string($requested) ? $calendar->fromKey($requested) : $current;

        $rules = WorkHoursRules::forPeriod($period, $settings);
        $facts = $reader->read($period, $calendar);
        $owed = (new ObligationCalculator($rules))->myHours($facts, $person->id);

        $done = (float) ($facts->hoursDone[$person->id] ?? 0.0);
        $left = max(0.0, round($owed->hours - $done, 2));

        $start = $period->start->toDateString();
        $entries = Entry::query()
            ->where(fn ($query) => $query->where('credit_person_id', $person->id)->orWhere('worker_person_id', $person->id))
            ->where(fn ($query) => $query->where('count_in_period', $start)
                ->orWhere(fn ($query) => $query->whereNull('count_in_period')->whereBetween('work_date', [$start, $period->end->toDateString()])))
            ->with(['task.project.group.parent', 'worker', 'creditTo', 'paperSheet'])
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->get();

        $enteredBy = User::query()
            ->whereIn('id', $entries->pluck('entered_by')->unique()->all())
            ->pluck('name', 'id');

        $jobs = null;
        if ($rules->boardNudge && $left > 0) {
            $open = BoardJob::query()
                ->where('state', 'open')
                ->whereNull('withdrawn_at')
                ->whereHas('task', fn ($task) => $task->whereNull('withdrawn_at'))
                ->get();
            if ($open->isNotEmpty()) {
                $jobs = ['count' => $open->count(), 'hours' => round((float) $open->sum('est_hours'), 2)];
            }
        }

        $next = $calendar->next($period);

        return view('workhours::my-hours', [
            'person' => $person,
            'period' => $period,
            'previous' => $calendar->previous($period),
            'next' => $next->start <= $today ? $next : null,
            'owed' => $owed,
            'done' => $done,
            'left' => $left,
            'entries' => $entries,
            'enteredBy' => $enteredBy,
            'jobs' => $jobs,
            'myUserId' => $request->user()->id,
        ]);
    }
}
