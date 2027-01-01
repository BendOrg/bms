<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Values\Hours;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Reports\HouseholdTasks;
use Modules\WorkHours\Reports\TaskHours;

/** From a period to its households, to one household's tasks, to one person's entries (#444). */
class HouseholdTasksController extends Controller
{
    public function __construct(private readonly RegisterReader $register) {}

    public function index(string $start, PeriodCalendar $calendar): View
    {
        Gate::authorize('view-wh-households');
        $period = $calendar->fromKey($start);

        return view('workhours::periods.households', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            'report' => HouseholdTasks::for($period, $this->register),
        ]);
    }

    public function household(string $start, int $household, PeriodCalendar $calendar): View
    {
        Gate::authorize('view-wh-households');
        $period = $calendar->fromKey($start);

        return view('workhours::periods.household', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            'line' => HouseholdTasks::for($period, $this->register)->household($household) ?? abort(404),
        ]);
    }

    public function person(string $start, Contact $person, PeriodCalendar $calendar): View
    {
        Gate::authorize('view-wh-households');
        abort_if($person->isOrganisation(), 404);
        $period = $calendar->fromKey($start);
        $tasks = HouseholdTasks::tasksOf($period, $person);

        return view('workhours::periods.person', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            'person' => $person,
            'homes' => HouseholdTasks::for($period, $this->register)->homesOf($person->id),
            'tasks' => $tasks,
            'hours' => Hours::sum(array_map(fn (TaskHours $task): Hours => $task->hours, $tasks)),
            'forOthers' => HouseholdTasks::workedForOthers($period, $person),
        ]);
    }
}
