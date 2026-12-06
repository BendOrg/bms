<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Group;
use Modules\Register\Models\Person;
use Modules\WorkHours\Entries\CarryOver;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;

class RecordController extends Controller
{
    public function create(Request $request, RecordingWindow $window, PolicySettings $settings, CarryOver $carryOver)
    {
        $user = $request->user();
        $forOthers = Gate::forUser($user)->allows('record-for-others');
        $person = $this->ownPerson($user);
        abort_unless($user->access_level !== AccessLevel::Auditor && ($person !== null || $forOthers), 403);

        $today = CarbonImmutable::now()->startOfDay();
        $thisPeriod = (new PeriodCalendar($settings))->containing($today);
        $rules = WorkHoursRules::forPeriod($thisPeriod, $settings);

        // Shown for the period of today's date; the date is chosen in the form, so the server
        // checks the choice again against the period of the date given and the person it counts for.
        // Someone recording for others sees it whenever carry-over is not off.
        $showCarry = ($forOthers && $rules->carryOver !== 'none')
            || ($person !== null && $carryOver->allowed($person->id, $thisPeriod));
        $carryChoices = $showCarry ? $carryOver->choices($thisPeriod) : [];

        $groups = Group::query()->whereNull('withdrawn_at')->with('parent')->get()
            ->sortBy(fn (Group $group) => $group->label(), SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
        $projects = Project::query()
            ->whereNull('completed_at')
            ->whereNull('withdrawn_at')
            ->whereIn('group_id', $groups->pluck('id'))
            ->with(['tasks' => fn ($query) => $query->open()->orderBy('name')])
            ->orderBy('name')
            ->get()
            ->groupBy('group_id');

        $everyone = $forOthers
            ? Person::query()->whereNull('withdrawn_at')->orderBy('first_name')->orderBy('last_name')->get()
            : collect();

        $entries = Entry::query()
            ->where(function ($query) use ($user, $person) {
                $query->where('entered_by', $user->id);
                if ($person !== null) {
                    $query->orWhere('worker_person_id', $person->id)->orWhere('credit_person_id', $person->id);
                }
            })
            ->where('work_date', '>=', $window->earliest($today)->toDateString())
            ->with(['task.project.group.parent', 'worker', 'creditTo'])
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->get();

        return view('workhours::record', [
            'today' => $today,
            'earliest' => $window->earliest($today),
            'maxHours' => RecordEntry::number($rules->maxHoursPerDay),
            'groups' => $groups->filter(fn (Group $group) => $projects->has($group->id))->values(),
            'projects' => $projects,
            'forOthers' => $forOthers,
            'person' => $person,
            'countsFor' => $forOthers ? $everyone : ($person !== null ? RecordEntry::countsFor($person) : collect()),
            'workers' => $everyone,
            'entries' => $entries,
            'carryChoices' => $carryChoices,
            'thisPeriod' => $thisPeriod,
        ]);
    }

    public function store(Request $request, RecordEntry $record)
    {
        $input = $request->only(['task_id', 'project_id', 'new_task_name', 'new_task_scope', 'work_date', 'hours', 'note', 'credit_person_id', 'worker_person_id', 'not_a_double', 'count_in_period']);
        if (($input['task_id'] ?? null) === 'new') {
            unset($input['task_id']);
        } else {
            unset($input['project_id'], $input['new_task_name'], $input['new_task_scope']);
        }

        $entry = $record->handle($request->user(), $input);

        return redirect('/work-hours/record')->with('status', 'Recorded '.RecordEntry::number($entry->hours).' hours on '.$entry->work_date->format('j F Y').'.');
    }

    private function ownPerson(Contact $user): ?Person
    {
        $person = $user->person;

        return $person !== null && $person->withdrawn_at === null ? $person : null;
    }
}
