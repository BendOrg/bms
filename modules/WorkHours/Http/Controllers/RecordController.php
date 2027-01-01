<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Support\BendDate;
use Modules\Core\Values\Hours;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Board\BoardJobs;
use Modules\WorkHours\Entries\CarryOver;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Entries\RecordLines;
use Modules\WorkHours\Http\Requests\RecordLinesRequest;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\CarryOverRule;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Pages\RecordTotals;
use Modules\WorkHours\Tasks\PickerSteps;
use Modules\WorkHours\Tasks\ProjectLists;

class RecordController extends Controller
{
    /** The last step's choice for a task not on the list yet. */
    private const NEW_TASK = 'Something not on the list';

    /** After the name of a job the person took, among the tasks. */
    private const OWN_JOB = ' (your job)';

    public function create(Request $request, RecordingWindow $window, PolicySettings $settings, CarryOver $carryOver, PeriodCalendar $calendar, Groups $groups, RegisterReader $register, RecordTotals $totals): View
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

        // Every group's tasks, for everyone: recording on one makes the worker a member of its group (#460). The jobs the
        // person took from the board are among them, for nobody else (#476).
        $groups = $groups->currentInTreeOrder();
        $projects = ProjectLists::open($groups, recordableBy: $user);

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
        // A job's value is "job:<task>", which shows the "Job completed" fields.
        $taskSteps = [];
        $taskValues = [];
        $newTasks = [];
        foreach ($groups->reject(fn (Group $shown) => $shown->isCommittee()) as $group) {
            $projectNames = PickerSteps::names($projects->get($group->id, collect()));
            foreach ($projects->get($group->id, collect()) as $project) {
                $taskNames = PickerSteps::names($project->tasks, [self::NEW_TASK]);
                foreach ($project->tasks as $task) {
                    $taskSteps[$task->id] = PickerSteps::of($group, $projectNames[$project->id], $taskNames[$task->id].($task->is_board ? self::OWN_JOB : ''));
                    $taskValues[$task->id] = ($task->is_board ? 'job:' : '').$task->id;
                }
                $newTasks[] = ['value' => 'new:'.$project->id, 'steps' => PickerSteps::list($group, $projectNames[$project->id], self::NEW_TASK)];
            }
        }
        // After a refused save the steps come back to what was picked, a new task included.
        $picked = old('task_id') === 'new' && old('project_id') ? 'new:'.old('project_id') : (string) old('task_id', '');
        $picked = $taskValues[$picked] ?? $picked;
        // "Record hours" beside a task brings it along (#470). One that takes no hours is not on the list, so nothing is picked.
        if (! Session::hasOldInput() && isset($taskSteps[$request->integer('task')])) {
            $picked = $taskValues[$request->integer('task')];
        }

        return view('workhours::record', [
            'taskSteps' => $taskSteps,
            'taskValues' => $taskValues,
            'ownJob' => self::OWN_JOB,
            'hasJobs' => collect($taskValues)->contains(fn (string $value): bool => str_starts_with($value, 'job:')),
            'newTasks' => PickerSteps::extra($newTasks),
            'pickedTask' => $picked,
            'today' => $today,
            'earliest' => $window->earliest($today),
            'maxHours' => Format::hours($rules->maxHoursPerDay),
            'projectGroups' => $groups->filter(fn (Group $group) => ! $group->isCommittee() && Gate::forUser($user)->allows('manage-group-tasks', $group))->values(),
            'groups' => $groups->filter(fn (Group $group) => $projects->has($group->id))->values(),
            'projects' => $projects,
            'person' => $person,
            'lines' => self::lines($register, $window, $user, $today),
            'blankLine' => self::peopleOn($user, RecordEntry::creditChoices($register, $today), null, null),
            'maxLines' => config()->integer('workhours.lines_per_save'),
            'totals' => $totals->for($user, $today),
            'entries' => $entries,
            'carryChoices' => $carryChoices,
            'thisPeriod' => $thisPeriod,
        ]);
    }

    public function store(RecordLinesRequest $request, RecordLines $record, BoardJobs $board): RedirectResponse
    {
        $user = $request->user();
        $job = $request->completedJob();
        [$recordedLines, $done] = $job !== null
            ? $board->recordAndComplete($user, $job, $request->lines(), $request->file('photo'))
            : [$record->handle($user, $request->taskInput(), $request->lines()), null];
        $entries = collect($recordedLines);

        $hours = Format::hours(Hours::sum($entries->map(fn (Entry $entry): Hours => $entry->hoursValue()))->toFloat());
        $recorded = $entries->count() === 1
            ? "Recorded {$hours} hours on {$entries->first()?->work_date->format('j F Y')}."
            : "Recorded {$hours} hours in {$entries->count()} lines.";
        if ($done !== null) {
            $recorded .= " The job \"{$done->task->name}\" is completed.";
        }
        // An earlier day further down moves the start of the same membership, so each person is told once.
        $joined = $entries->filter(fn (Entry $entry): bool => $entry->joinedGroup !== null)->unique('worker_contact_id')
            ->map(fn (Entry $entry): string => ($entry->worker_contact_id === $user->id ? "You're" : $entry->worker->getAttribute('name').' is')." now a member of {$entry->joinedGroup?->label()} too.");

        return redirect()->route('wh.record')->with('status', $joined->prepend($recorded)->implode(' '));
    }

    /** Who did the work and whom it counts for, for the work date the form now shows (#417). */
    public function people(Request $request, RegisterReader $register, RecordingWindow $window): View
    {
        $user = $request->user();
        abort_unless(Gate::forUser($user)->any(['record-for-others', 'record-own-hours']), 403);
        // The form sends the one line whose date changed, under its own number.
        $lines = $request->query('lines');
        $number = is_array($lines) ? array_key_first($lines) : null;
        $line = is_int($number) && is_array($lines[$number]) ? $lines[$number] : [];
        $on = self::listDay($window, $user, $line['work_date'] ?? null, CarbonImmutable::now()->startOfDay());

        return view('workhours::record._people', ['n' => $number ?? 0] + self::peopleOn($user, RecordEntry::creditChoices($register, $on), $line['worker_contact_id'] ?? null, $line['credit_contact_id'] ?? null));
    }

    /**
     * The day whose people a line lists. A date that takes no hours lists today's, so a resident cannot look up who
     * lived at Bend on any day in the past (#477).
     */
    private static function listDay(RecordingWindow $window, Contact $user, mixed $sent, CarbonImmutable $today): CarbonImmutable
    {
        $day = BendDate::dayOr($sent, $today);

        return $window->allows($day, $today) || Gate::forUser($user)->allows('record-for-others') ? $day : $today;
    }

    /**
     * The form's lines: one, or after a refused save those that were sent, each with the people for its own date.
     *
     * @return array<int|string, array{me: Contact, forOthers: bool, workers: Collection<int, Contact>, countsFor: Collection<int, Contact>, chosenWorker: string, chosen: string}>
     */
    private static function lines(RegisterReader $register, RecordingWindow $window, Contact $user, CarbonImmutable $today): array
    {
        $sent = array_filter((array) old('lines', []), fn (mixed $line, int|string $number): bool => is_int($number) && is_array($line), ARRAY_FILTER_USE_BOTH);
        // The page never sends more than this; a request that does is refused, and only the first lines come back.
        $sent = array_slice($sent, 0, config()->integer('workhours.lines_per_save'), true);
        // Lines on the same day share one list, so each day is read once.
        $choices = [];
        $lines = array_map(function (array $line) use ($register, $window, $user, $today, &$choices): array {
            $on = self::listDay($window, $user, $line['work_date'] ?? null, $today);
            $choices[$on->toDateString()] ??= RecordEntry::creditChoices($register, $on);

            return self::peopleOn($user, $choices[$on->toDateString()], $line['worker_contact_id'] ?? null, $line['credit_contact_id'] ?? null);
        }, $sent);

        return $lines !== [] ? $lines : [self::peopleOn($user, RecordEntry::creditChoices($register, $today), null, null)];
    }

    /**
     * The pickers' lists and choices for the day: the workers (for someone who records for others) and whom the
     * hours may count for, both only people who lived at Bend or owned a lot there that day (#417).
     *
     * @param  Collection<int, Contact>  $countsFor  RecordEntry::creditChoices() for the line's day
     * @return array{me: Contact, forOthers: bool, workers: Collection<int, Contact>, countsFor: Collection<int, Contact>, chosenWorker: string, chosen: string}
     */
    private static function peopleOn(Contact $user, Collection $countsFor, mixed $worker, mixed $credit): array
    {
        $forOthers = Gate::forUser($user)->allows('record-for-others');

        return [
            'me' => $user,
            'forOthers' => $forOthers,
            'workers' => $forOthers ? $countsFor : collect(),
            'countsFor' => $countsFor,
            'chosenWorker' => is_scalar($worker) ? (string) $worker : '',
            'chosen' => is_scalar($credit) ? (string) $credit : '',
        ];
    }
}
