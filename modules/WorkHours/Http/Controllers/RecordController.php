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

        // The task is picked a step at a time: group, team, project, then a task or a new one under that project,
        // sent as "new:<project>" (#417). Each listed task's steps by its id; the new ones go to the script only.
        $taskSteps = [];
        $newTasks = [];
        foreach ($groups->reject(fn (Group $shown) => $shown->isCommittee()) as $group) {
            foreach ($projects->get($group->id, collect()) as $project) {
                foreach ($project->tasks as $task) {
                    $taskSteps[$task->id] = PickerSteps::of($group, $project->name, $task->name);
                }
                $newTasks[] = ['value' => 'new:'.$project->id, 'steps' => PickerSteps::list($group, $project->name, self::NEW_TASK)];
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
            'groups' => $groups->filter(fn (Group $group) => $projects->has($group->id))->values(),
            'projects' => $projects,
            'forOthers' => $forOthers,
            'person' => $person,
            // Whom the hours may count for depends on the work date; the date field reloads the list (#417).
            'countsFor' => self::countsForOn($register, $person, $forOthers, self::dayOr(old('work_date'), $today)),
            'chosen' => (string) old('credit_contact_id', ''),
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

    /** The list of whom the hours may count for, for the work date the form now shows (#417). */
    public function countsFor(Request $request, RegisterReader $register): View
    {
        $user = $request->user();
        $forOthers = Gate::forUser($user)->allows('record-for-others');
        abort_unless($forOthers || Gate::forUser($user)->allows('record-own-hours'), 403);
        $on = self::dayOr($request->query('work_date'), CarbonImmutable::now()->startOfDay());

        return view('workhours::record._counts-for', [
            'forOthers' => $forOthers,
            'countsFor' => self::countsForOn($register, $user, $forOthers, $on),
            'chosen' => (string) $request->query('credit_contact_id', ''),
        ]);
    }

    /** @return Collection<int, Contact> */
    private static function countsForOn(RegisterReader $register, Contact $person, bool $forOthers, CarbonImmutable $on): Collection
    {
        return $forOthers
            ? RecordEntry::owingOn($register, $on)->orderBy('first_name')->orderBy('last_name')->get()
            : RecordEntry::countsFor($person, $on);
    }

    /** The day given as Y-m-d, or the fallback for anything else. */
    private static function dayOr(mixed $given, CarbonImmutable $fallback): CarbonImmutable
    {
        if (! is_string($given) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $given) !== 1) {
            return $fallback;
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $given);

        return $day !== null && $day->format('Y-m-d') === $given ? $day : $fallback;
    }
}
