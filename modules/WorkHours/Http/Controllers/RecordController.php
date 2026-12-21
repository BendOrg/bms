<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\PolicySettings;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Entries\CarryOver;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Http\Requests\RecordHoursRequest;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\CarryOverRule;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Tasks\PickerSteps;
use Modules\WorkHours\Tasks\ProjectLists;

class RecordController extends Controller
{
    public function create(Request $request, RecordingWindow $window, PolicySettings $settings, CarryOver $carryOver, PeriodCalendar $calendar, Groups $groups): View
    {
        $user = $request->user();
        $forOthers = Gate::forUser($user)->allows('record-for-others');
        $person = $user;
        // Someone who neither records their own hours nor anyone else's (the auditor) gets no form.
        abort_unless($forOthers || Gate::forUser($user)->allows('record-own-hours'), 403);

        $today = CarbonImmutable::now()->startOfDay();
        $thisPeriod = $calendar->containing($today);
        $rules = WorkHoursRules::forPeriod($thisPeriod, $settings);

        // Shown for the period of today's date; the date is chosen in the form, so the server
        // checks the choice again against the period of the date given and the person it counts for.
        // Someone recording for others sees it whenever carry-over is not off.
        $showCarry = ($forOthers && $rules->carryOver !== CarryOverRule::None)
            || $carryOver->allowed($person->id, $thisPeriod);
        // A period closed for recording is not offered (#200).
        $carryChoices = $showCarry
            ? array_values(array_filter($carryOver->choices($thisPeriod), fn ($choice) => $choice->start >= $window->earliest($today)))
            : [];

        // A resident sees only the groups they were a member of while the dates are open (#394). Someone recording
        // for others picks the worker in the form, so they see every group and the save checks the worker's.
        $theirs = $groups->memberGroupIds($user->id, $window->earliest($today), $today);
        $groups = $groups->currentInTreeOrder();
        if (! $forOthers) {
            $groups = $groups->filter(fn (Group $group) => in_array($group->id, $theirs, true))->values();
        }
        $projects = ProjectLists::open($groups);

        $everyone = $forOthers
            ? Contact::offerable()->people()->orderBy('first_name')->orderBy('last_name')->get()
            : collect();

        $entries = Entry::query()
            ->where(function ($query) use ($user) {
                $query->where('entered_by', $user->id)
                    ->orWhere('worker_contact_id', $user->id)
                    ->orWhere('credit_contact_id', $user->id);
            })
            ->where('work_date', '>=', $window->earliest($today)->toDateString())
            ->with(['task.project.group.parent', 'worker', 'creditTo'])
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->get();

        // The task and the new task's project are picked a step at a time (#417): each choice's steps, by its id.
        $taskSteps = [];
        $projectSteps = [];
        foreach ($groups as $group) {
            foreach ($projects->get($group->id, collect()) as $project) {
                $projectSteps[$project->id] = PickerSteps::of($group, $project->name);
                foreach ($project->tasks as $task) {
                    $taskSteps[$task->id] = PickerSteps::of($group, $project->name.' › '.$task->name);
                }
            }
        }

        return view('workhours::record', [
            'taskSteps' => $taskSteps,
            'projectSteps' => $projectSteps,
            'newTaskStep' => PickerSteps::alone('Something not on the list'),
            'today' => $today,
            'earliest' => $window->earliest($today),
            'maxHours' => Format::hours($rules->maxHoursPerDay),
            'groups' => $groups->filter(fn (Group $group) => $projects->has($group->id))->values(),
            'projects' => $projects,
            'forOthers' => $forOthers,
            'person' => $person,
            'countsFor' => $forOthers ? $everyone : RecordEntry::countsFor($person),
            'workers' => $everyone,
            'entries' => $entries,
            'carryChoices' => $carryChoices,
            'thisPeriod' => $thisPeriod,
        ]);
    }

    public function store(RecordHoursRequest $request, RecordEntry $record): RedirectResponse
    {
        $entry = $record->handle($request->user(), $request->entryInput());

        return redirect()->route('wh.record')->with('status', 'Recorded '.Format::hours($entry->hours).' hours on '.$entry->work_date->format('j F Y').'.');
    }
}
