<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\PeriodEntries;

class MyHoursController extends Controller
{
    public function __invoke(Request $request, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings)
    {
        $person = $request->user();

        $today = CarbonImmutable::now()->startOfDay();
        $current = $calendar->containing($today);
        $requested = $request->query('period');
        $period = is_string($requested) ? $calendar->fromKey($requested) : $current;

        $rules = WorkHoursRules::forPeriod($period, $settings);
        $facts = $reader->read($period, $calendar);
        $owed = (new ObligationCalculator($rules))->myHours($facts, $person->id);

        $done = (float) ($facts->hoursDone[$person->id] ?? 0.0);
        $left = max(0.0, round($owed->hours - $done, 2));

        // Withdrawn entries stay in the list, struck through.
        $entries = PeriodEntries::countsIn(Entry::query(), $period)
            ->where(fn ($query) => $query->where('credit_contact_id', $person->id)->orWhere('worker_contact_id', $person->id))
            ->with(['task.project.group.parent', 'worker', 'creditTo', 'paperSheet'])
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->get();

        $enteredBy = Contact::query()
            ->whereIn('id', $entries->pluck('entered_by')->unique()->all())
            ->get()->mapWithKeys(fn (Contact $c) => [$c->id => $c->name]);

        $jobs = null;
        // A former resident cannot take a job, so is not pointed at the board.
        if ($left > 0 && ! $person->isFormerResident()) {
            $open = BoardJob::query()->live()->where('state', 'open')->get();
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
