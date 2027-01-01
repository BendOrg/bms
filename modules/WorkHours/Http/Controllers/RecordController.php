<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\Register\Api\RegisterReader;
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
    /** The last step's choice for a task not on the list yet. */
    private const NEW_TASK = 'Something not on the list';

    public function create(Request $request, RecordingWindow $window, PolicySettings $settings, CarryOver $carryOver, PeriodCalendar $calendar, Groups $groups, RegisterReader $register): View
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

        // Every group's tasks, for everyone: recording on one makes the worker a member of its group (#460).
        $groups = $groups->currentInTreeOrder();
        $projects = ProjectLists::open($groups);

        $entries = Entry::query()
            ->where(function ($query) use ($user) {
                $query->where('entered_by', $user->id)
                    ->orWhere('worker_contact_id', $user->id)
                    ->orWhere('credit_contact_id', $user->id);
            })
            ->where('work_date', '>=', $window->earliest($today)->toDateString())
            ->with(['task.project.group.parent', 'worker', 'creditTo'])
            ->withExists(['questions as is_asked' => fn ($question) => $question->open()])
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->get();

        // The task is picked a step at a time: group, team, project, then a task or a new one under that project,
        // sent as "new:<project>" (#417). Each listed task's steps by its id; the new ones go to the script only.
        $taskSteps = [];
        $newTasks = [];
        foreach ($groups->reject(fn (Group $shown) => $shown->isCommittee()) as $group) {
            $projectNames = PickerSteps::names($projects->get($group->id, collect()));
            foreach ($projects->get($group->id, collect()) as $project) {
                $taskNames = PickerSteps::names($project->tasks, [self::NEW_TASK]);
                foreach ($project->tasks as $task) {
                    $taskSteps[$task->id] = PickerSteps::of($group, $projectNames[$project->id], $taskNames[$task->id]);
                }
                $newTasks[] = ['value' => 'new:'.$project->id, 'steps' => PickerSteps::list($group, $projectNames[$project->id], self::NEW_TASK)];
            }
        }
        // After a refused save the steps come back to what was picked, a new task included.
        $picked = old('task_id') === 'new' && old('project_id') ? 'new:'.old('project_id') : (string) old('task_id', '');

        return view('workhours::record', [
            'taskSteps' => $taskSteps,
            'newTasks' => PickerSteps::extra($newTasks),
            'pickedTask' => $picked,
            'today' => $today,
            'earliest' => $window->earliest($today),
            'maxHours' => Format::hours($rules->maxHoursPerDay),
            'projectGroups' => $groups->filter(fn (Group $group) => ! $group->isCommittee() && Gate::forUser($user)->allows('manage-group-tasks', $group))->values(),
            'groups' => $groups->filter(fn (Group $group) => $projects->has($group->id))->values(),
            'projects' => $projects,
            'person' => $person,
        ] + self::peopleOn($register, $user, BendDate::dayOr(old('work_date'), $today), old('worker_contact_id'), old('credit_contact_id')) + [
            'entries' => $entries,
            'carryChoices' => $carryChoices,
            'thisPeriod' => $thisPeriod,
        ]);
    }

    public function store(RecordHoursRequest $request, RecordEntry $record): RedirectResponse
    {
        $entry = $record->handle($request->user(), $request->entryInput());

        $who = $entry->worker_contact_id === $request->user()->id ? "You're" : $entry->worker->getAttribute('name').' is';
        $joined = $entry->joinedGroup === null ? '' : " {$who} now a member of {$entry->joinedGroup->label()} too.";

        return redirect()->route('wh.record')->with('status', 'Recorded '.Format::hours($entry->hours).' hours on '.$entry->work_date->format('j F Y').'.'.$joined);
    }

    /** Who did the work and whom it counts for, for the work date the form now shows (#417). */
    public function people(Request $request, RegisterReader $register): View
    {
        $user = $request->user();
        abort_unless(Gate::forUser($user)->any(['record-for-others', 'record-own-hours']), 403);
        $on = BendDate::dayOr($request->query('work_date'), CarbonImmutable::now()->startOfDay());

        return view('workhours::record._people', self::peopleOn($register, $user, $on, $request->query('worker_contact_id'), $request->query('credit_contact_id')));
    }

    /**
     * The pickers' lists and choices for the day: the workers (for someone who records for others) and whom the
     * hours may count for, both only people who lived at Bend or owned a lot there that day (#417).
     *
     * @return array{forOthers: bool, workers: Collection<int, Contact>, countsFor: Collection<int, Contact>, chosenWorker: string, chosen: string}
     */
    private static function peopleOn(RegisterReader $register, Contact $user, CarbonImmutable $on, mixed $worker, mixed $credit): array
    {
        $forOthers = Gate::forUser($user)->allows('record-for-others');
        $countsFor = RecordEntry::creditChoices($register, $user, $user, $on);

        return [
            'forOthers' => $forOthers,
            'workers' => $forOthers ? $countsFor : collect(),
            'countsFor' => $countsFor,
            'chosenWorker' => is_scalar($worker) ? (string) $worker : '',
            'chosen' => is_scalar($credit) ? (string) $credit : '',
        ];
    }
}
