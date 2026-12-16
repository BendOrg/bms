<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Register\Api\Groups;
use Modules\Register\Models\Group;
use Modules\WorkHours\Board\BoardJobs;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Entries\DoubleCheck;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Tasks\TaskStatus;

/**
 * The job board: open jobs to take, the form to post one, and the claimed jobs the user may check.
 * "My jobs" lists the jobs the user took, with the claim form.
 */
class BoardController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $groups = app(Groups::class)->current();
        $projects = Project::query()
            ->whereNull('completed_at')
            ->whereNull('withdrawn_at')
            ->whereIn('group_id', $groups->pluck('id'))
            ->orderBy('name')
            ->get()
            ->groupBy('group_id');

        $toCheck = $this->jobs(JobState::Claimed)
            ->with('taker', 'claimEntry')
            ->get()
            ->filter(fn (BoardJob $job) => Gate::forUser($user)->allows('check-board-job', $job))
            ->values();

        $open = $this->jobs(JobState::Open)->live()->get();
        $withdrawable = $open->filter(fn (BoardJob $job) => Gate::forUser($user)->allows('withdraw-board-job', $job))->pluck('id');

        return view('workhours::board.index', [
            'open' => $open,
            'withdrawable' => $withdrawable,
            'toCheck' => $toCheck,
            'groups' => $groups,
            'projects' => $projects,
            'canPost' => $this->onRegister($request),
            'today' => CarbonImmutable::today(),
        ]);
    }

    public function mine(Request $request, RecordingWindow $window, DoubleCheck $doubles)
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

        $today = CarbonImmutable::today();

        return view('workhours::board.mine', [
            'jobs' => $jobs,
            'today' => $today,
            'earliest' => $window->earliest($today),
            // The claim form starts on today, so it says what is left of today.
            'claimLimit' => $jobs->getCollection()->contains(fn (BoardJob $job) => $job->state === JobState::Taken) ? $doubles->claimLimit($person->id, $today) : null,
        ]);
    }

    public function store(Request $request, BoardJobs $board)
    {
        Gate::authorize('use-board');
        $data = $request->validate([
            'where' => ['required', 'string'],
            'what' => ['required', 'string', 'max:160'],
            'details' => ['nullable', 'string', 'max:1000'],
            'est_hours' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:999.99'],
            'needed_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ], [
            'where.required' => 'Pick the group the job is for.',
            'what.required' => 'Say what the job is.',
            'what.max' => 'Say what the job is in up to 160 characters.',
            'details.max' => 'Keep the details to 1000 characters.',
            'est_hours.*' => 'Give the estimated hours as a number more than 0, for example 2.5, or leave it empty.',
            'needed_by.date_format' => 'Give the date it is needed by, or leave it empty.',
            'needed_by.after_or_equal' => 'The date it is needed by cannot be in the past.',
        ]);

        [$group, $project] = $this->where($data['where']);

        $job = $board->post(
            $request->user(), $group, $project, $data['what'], $data['details'] ?? null,
            isset($data['est_hours']) ? (float) $data['est_hours'] : null, $data['needed_by'] ?? null,
        );

        return redirect('/work-hours/board')->with('status', $job->task->approved_at !== null
            ? "The job \"{$job->task->name}\" is on the board."
            : "The job \"{$job->task->name}\" is on the board. The group's convenors have been told about it.");
    }

    public function take(Request $request, BoardJob $job, BoardJobs $board)
    {
        $board->take($request->user(), $job);

        return redirect('/work-hours/board/mine')->with('status', 'The job is yours. Claim it here when it is done.');
    }

    public function giveBack(Request $request, BoardJob $job, BoardJobs $board)
    {
        $board->giveBack($request->user(), $job);

        return redirect('/work-hours/board/mine')->with('status', 'The job is back on the board.');
    }

    public function claim(Request $request, BoardJob $job, BoardJobs $board)
    {
        $data = $request->validate([
            'work_date' => ['required', 'string'],
            'hours' => ['required', 'numeric'],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic', 'max:5120'],
        ], [
            'work_date.required' => 'Give the date the job was finished.',
            'hours.*' => 'Give the total hours as a number, for example 2.5.',
            'note.max' => 'Keep the note to 255 characters.',
            'photo.mimes' => 'The photo must be an image: JPEG, PNG, WebP or HEIC.',
            'photo.max' => 'The photo must be 5 MB or smaller.',
            'photo.file' => 'The photo did not upload; try again.',
        ]);

        $entry = $board->claim($request->user(), $job, $data['work_date'], (float) $data['hours'], $request->file('photo'), $data['note'] ?? null);

        return redirect('/work-hours/board/mine')->with('status', 'Claimed '.RecordEntry::number($entry->hours).' hours. They count already; the group will check the job.');
    }

    public function done(Request $request, BoardJob $job, BoardJobs $board)
    {
        $board->markDone($request->user(), $job);

        return redirect('/work-hours/board')->with('status', 'The job is marked done.');
    }

    public function notFinished(Request $request, BoardJob $job, BoardJobs $board)
    {
        $note = $request->input('note');
        $board->notFinished($request->user(), $job, is_string($note) ? $note : '');

        return redirect('/work-hours/board')->with('status', 'The job is back with the person who took it, and the claimed hours are withdrawn.');
    }

    public function withdraw(Request $request, BoardJob $job, BoardJobs $board)
    {
        $reason = $request->input('reason');
        $board->withdraw($request->user(), $job, is_string($reason) ? $reason : '');

        return redirect('/work-hours/board')->with('status', 'The job is withdrawn and has left the board.');
    }

    /**
     * Jobs in one state, with their group, soonest needed first. Open jobs are narrowed to live ones;
     * a claimed job stays to be checked even under a completed project or a withdrawn group.
     *
     * @return Builder<BoardJob>
     */
    private function jobs(JobState $state): Builder
    {
        return BoardJob::query()
            ->where('state', $state)
            ->whereNull('withdrawn_at')
            ->whereHas('task', fn (Builder $task) => $task->whereNull('withdrawn_at')->where('status', TaskStatus::Listed))
            ->with('task.project.group.parent')
            ->orderByRaw('needed_by IS NULL')
            ->orderBy('needed_by')
            ->orderBy('id');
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
            $group = Group::query()->whereNull('withdrawn_at')->find((int) $m[1]);
            if ($group !== null) {
                return [$group, null];
            }
        } elseif (preg_match('/^project:(\d+)$/', $raw, $m)) {
            $project = Project::query()->with('group')->whereNull('completed_at')->whereNull('withdrawn_at')->find((int) $m[1]);
            if ($project !== null && $project->group->withdrawn_at === null) {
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
