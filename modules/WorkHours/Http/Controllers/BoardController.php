<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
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
 * The job board: the jobs the user took, with the claim form, then the open jobs to take and the form to post one.
 */
class BoardController extends Controller
{
    private const DONE_PER_PAGE = 50;

    public function __construct(private readonly Groups $groups) {}

    public function index(Request $request, RecordingWindow $window, DoubleCheck $doubles): View
    {
        $user = $request->user();
        $today = BendDate::today();
        $taken = self::jobsOf($user, JobState::Taken)->get();

        // The Coordination Committee holds no projects or General jobs, so it is not offered as a place to post.
        $groups = $this->groups->currentInTreeOrder()->reject(fn (Group $group) => $group->isCommittee())->values();
        $projects = ProjectLists::open($groups, withTasks: false);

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
            'groups' => $groups,
            'projects' => $projects,
            // The group's own "General jobs" project is offered as the group itself.
            'generalProject' => BoardJobs::GENERAL,
            'canPost' => $this->onRegister($request),
            'taken' => $taken,
            // Opens its fold when a page further back is asked for.
            'done' => self::jobsOf($user, JobState::Claimed, JobState::Done)->paginate(self::DONE_PER_PAGE, pageName: 'done')->fragment('my-done-jobs'),
            'today' => $today,
            'earliest' => $window->earliest($today),
            // The claim form starts on today, so it says what is left of today.
            'claimLimit' => $taken->isNotEmpty() ? $doubles->claimLimit($user->id, $today) : null,
        ]);
    }

    /** "My jobs" was a page of its own until #473; its address leads to the board, where they are now at the top. */
    public function mine(): RedirectResponse
    {
        return redirect()->route('wh.board.index');
    }

    /**
     * The jobs the person took, the latest first.
     *
     * @return Builder<BoardJob>
     */
    private static function jobsOf(Contact $person, JobState ...$states): Builder
    {
        return BoardJob::query()
            ->where('taken_by_contact_id', $person->id)
            ->whereIn('state', $states)
            ->whereNull('withdrawn_at')
            ->with(['task.project.group.parent', 'claimEntry'])
            ->orderByDesc('updated_at')->orderByDesc('id');
    }

    public function store(PostBoardJobRequest $request, BoardJobs $board): RedirectResponse
    {
        $data = $request->validated();

        [$group, $project] = $this->where($data['where']);

        $job = $board->post(
            $request->user(), $group, $project, $data['what'], $data['details'] ?? null,
            isset($data['est_hours']) ? (float) $data['est_hours'] : null, $data['needed_by'] ?? null,
        );

        return redirect()->route('wh.board.index')->with('status', "The job \"{$job->task->name}\" is on the board.");
    }

    public function take(Request $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $board->take($request->user(), $job);

        return redirect()->route('wh.board.index')->with('status', 'The job is yours. Claim it here when it is done.');
    }

    public function giveBack(Request $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $board->giveBack($request->user(), $job);

        return redirect()->route('wh.board.index')->with('status', 'The job is back on the board.');
    }

    public function claim(ClaimBoardJobRequest $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $data = $request->validated();

        $entry = $board->claim($request->user(), $job, $data['work_date'], (float) $data['hours'], $request->file('photo'), $data['note'] ?? null);

        return redirect()->route('wh.board.index')->with('status', 'Claimed '.Format::hours($entry->hours).' hours. They count, and the job is done.');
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
