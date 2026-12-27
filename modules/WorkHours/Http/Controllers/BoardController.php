<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Pages\Format;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Board\BoardJobs;
use Modules\WorkHours\Board\BoardLists;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Entries\DoubleCheck;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Http\Requests\ClaimBoardJobRequest;
use Modules\WorkHours\Http\Requests\PostBoardJobRequest;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Tasks\PickerSteps;
use Modules\WorkHours\Tasks\ProjectLists;

/**
 * The job board: open jobs to take, the form to post one, and the claimed jobs the user may check.
 * "My jobs" lists the jobs the user took, with the claim form.
 */
class BoardController extends Controller
{
    public function __construct(private readonly Groups $groups) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        // The Coordination Committee holds no projects or General jobs, so it is not offered as a place to post.
        $groups = $this->groups->currentInTreeOrder()->reject(fn (Group $group) => $group->isCommittee())->values();
        $projects = ProjectLists::open($groups, withTasks: false);

        $toCheck = BoardLists::toCheck($user, ['taker', 'claimEntry']);

        $open = BoardLists::inState(JobState::Open)->live()->get();
        $withdrawable = $open->filter(fn (BoardJob $job) => Gate::forUser($user)->allows('withdraw-board-job', $job))->pluck('id');

        // Where to post, picked a step at a time (#417): each choice's steps, by its value.
        $steps = [];
        foreach ($groups as $group) {
            $steps['group:'.$group->id] = PickerSteps::of($group, 'General jobs');
            $projectNames = PickerSteps::names($projects->get($group->id, collect()));
            foreach ($projects->get($group->id, collect()) as $project) {
                $steps['project:'.$project->id] = PickerSteps::of($group, $projectNames[$project->id]);
            }
        }

        return view('workhours::board.index', [
            'steps' => $steps,
            'open' => $open,
            'withdrawable' => $withdrawable,
            'toCheck' => $toCheck,
            'groups' => $groups,
            'projects' => $projects,
            // The group's own "General jobs" project is offered as the group itself.
            'generalProject' => BoardJobs::GENERAL,
            'canPost' => $this->onRegister($request),
            'today' => BendDate::today(),
        ]);
    }

    public function mine(Request $request, RecordingWindow $window, DoubleCheck $doubles): View
    {
        $person = $request->user();

        $jobs = BoardJob::query()
            ->where('taken_by_contact_id', $person->id)
            ->whereIn('state', [JobState::Taken, JobState::Claimed, JobState::Done])
            ->whereNull('withdrawn_at')
            ->with(['task.project.group.parent', 'claimEntry'])
            ->orderByRaw("FIELD(state, 'taken', 'claimed', 'done')")
            ->orderByDesc('updated_at')
            // Taken and claimed jobs come first, so the pages only push back done ones (#208).
            ->paginate(50);

        $today = BendDate::today();

        return view('workhours::board.mine', [
            'jobs' => $jobs,
            'today' => $today,
            'earliest' => $window->earliest($today),
            // The claim form starts on today, so it says what is left of today.
            'claimLimit' => $jobs->getCollection()->contains(fn (BoardJob $job) => $job->state === JobState::Taken) ? $doubles->claimLimit($person->id, $today) : null,
        ]);
    }

    public function store(PostBoardJobRequest $request, BoardJobs $board): RedirectResponse
    {
        $data = $request->validated();

        [$group, $project] = $this->where($data['where']);

        $job = $board->post(
            $request->user(), $group, $project, $data['what'], $data['details'] ?? null,
            isset($data['est_hours']) ? (float) $data['est_hours'] : null, $data['needed_by'] ?? null,
        );

        return redirect()->route('wh.board.index')->with('status', $job->task->approved_at !== null
            ? "The job \"{$job->task->name}\" is on the board."
            : "The job \"{$job->task->name}\" is on the board. The group's convenors have been told about it.");
    }

    public function take(Request $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $board->take($request->user(), $job);

        return redirect()->route('wh.board.mine')->with('status', 'The job is yours. Claim it here when it is done.');
    }

    public function giveBack(Request $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $board->giveBack($request->user(), $job);

        return redirect()->route('wh.board.mine')->with('status', 'The job is back on the board.');
    }

    public function claim(ClaimBoardJobRequest $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $data = $request->validated();

        $entry = $board->claim($request->user(), $job, $data['work_date'], (float) $data['hours'], $request->file('photo'), $data['note'] ?? null);

        return redirect()->route('wh.board.mine')->with('status', 'Claimed '.Format::hours($entry->hours).' hours. They count already; the group will check the job.');
    }

    public function done(Request $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $board->markDone($request->user(), $job);

        return redirect()->route('wh.board.index')->with('status', 'The job is marked done.');
    }

    public function notFinished(Request $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $note = $request->input('note');
        $board->notFinished($request->user(), $job, is_string($note) ? $note : '');

        return redirect()->route('wh.board.index')->with('status', 'The job is back with the person who took it, and the claimed hours are withdrawn.');
    }

    public function withdraw(Request $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $reason = $request->input('reason');
        $board->withdraw($request->user(), $job, is_string($reason) ? $reason : '');

        return redirect()->route('wh.board.index')->with('status', 'The job is withdrawn and has left the board.');
    }

    /**
     * The group and (optional) project picked in the form: "group:<id>" for the group's
     * General jobs, "project:<id>" for one of its projects.
     *
     * @return array{0: Group, 1: ?Project}
     */
    private function where(string $raw): array
    {
        if (preg_match('/^group:(\d+)$/', $raw, $m)) {
            $group = $this->groups->find((int) $m[1]);
            if ($group !== null) {
                return [$group, null];
            }
        } elseif (preg_match('/^project:(\d+)$/', $raw, $m)) {
            $project = Project::query()->with('group')->whereNull('completed_at')->whereNull('withdrawn_at')->find((int) $m[1]);
            if ($project !== null && $project->group instanceof Group && Groups::isCurrent($project->group)) {
                return [$project->group, $project];
            }
        }

        throw ValidationException::withMessages(['where' => 'Pick a group, or one of its open projects.']);
    }

    private function onRegister(Request $request): bool
    {
        $user = $request->user();

        return $user->withdrawn_at === null && Gate::forUser($user)->allows('use-board');
    }
}
