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
use Modules\WorkHours\Groups\GroupPages;
use Modules\WorkHours\Http\Requests\CompleteBoardJobRequest;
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

    public function index(Request $request): View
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
            ->with(['task' => BoardLists::withHours(...)])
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

        return redirect()->route('wh.board.index')->with('status', 'The job is yours. Record your hours on it as you go, and mark it as completed when it is done.');
    }

    public function giveBack(Request $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $board->giveBack($request->user(), $job);

        return redirect()->route('wh.board.index')->with('status', 'The job is back on the board. Hours recorded on it stay.');
    }

    public function complete(CompleteBoardJobRequest $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $done = $board->complete($request->user(), $job, $request->file('photo'));

        return redirect()->route('wh.board.index')->with('status', "The job \"{$done->task->name}\" is completed, finished on ".Format::dateLong($done->finished_on).'.');
    }

    /** From the person's own jobs, or from Closed tasks and projects, which it goes back to. */
    public function reopen(Request $request, BoardJob $job, BoardJobs $board): RedirectResponse
    {
        $open = $board->reopen($request->user(), $job);
        $whose = match (true) {
            ! $open->isTaken() => 'back on the board',
            $open->taken_by_contact_id === $request->user()->id => 'yours again',
            default => 'back with the person who took it',
        };

        return redirect()->to($request->input('back') === 'closed' ? GroupPages::closedWork($request) : route('wh.board.index', [], false))
            ->with('status', "The job \"{$open->task->name}\" is open again and {$whose}. Its hours stay.");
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
