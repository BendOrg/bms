<?php

namespace Modules\WorkHours\Pages;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\PageSlots;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Board\BoardLists;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\MyHoursFigures;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\Owed;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Reports\HouseholdFigures;
use Modules\WorkHours\Tasks\TasksToApprove;
use Modules\WorkHours\WorkHoursServiceProvider;
use UnexpectedValueException;

/**
 * What work hours adds to the home page (#396): its tiles, the viewer's hours left this period, and the tasks,
 * paper sheets and board jobs waiting for the viewer's roles. Each line asks the same gates as the page it links to.
 */
final class HomeLines
{
    public function __construct(
        private readonly PeriodCalendar $calendar,
        private readonly MyHoursFigures $figures,
        private readonly TasksToApprove $tasksToApprove,
    ) {}

    public function register(PageSlots $slots): void
    {
        // Before the register's My details (90). A leaving user records nothing, as on My hours.
        $slots->add('home.actions', WorkHoursServiceProvider::KEY, 'workhours::home.actions', function (array $context): ?array {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact || $viewer->isLeavingUser()) {
                return null;
            }
            $gate = Gate::forUser($viewer);
            $board = $gate->allows('use-board');

            return [
                'record' => $gate->allows('record-own-hours') || $gate->allows('record-for-others'),
                'board' => $board,
                // The open jobs are counted only for someone the job board tile is shown to.
                'jobs' => $board ? $this->figures->jobsNote($viewer, $this->current($viewer)['left'] ?? 0.0) : null,
                'paper' => $gate->allows('manage-paper-sheets'),
            ];
        }, 10);

        // A leaving user still sees their own hours.
        $slots->add('home.you.summary', WorkHoursServiceProvider::KEY, 'workhours::home.hours', function (array $context): ?array {
            $viewer = $context['viewer'];
            $figures = $viewer instanceof Contact ? $this->current($viewer) : null;
            if ($figures === null) {
                return null;
            }

            return [
                'owed' => $figures['owed']->hours,
                'left' => $figures['left'],
                'due' => $figures['period']->end,
                // The households the viewer lives in; those on a lot they only own stay on My hours.
                'households' => array_values(array_filter($figures['households'], fn (HouseholdFigures $household): bool => $household->householdId !== null && $household->people !== null)),
            ];
        });

        $slots->add('home.roles', WorkHoursServiceProvider::KEY, 'workhours::home.waiting', function (array $context): ?array {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact) {
                return null;
            }
            $lines = [
                'tasks' => $this->tasksByGroup($viewer),
                'sheets' => Gate::forUser($viewer)->allows('manage-paper-sheets')
                    ? PaperSheet::query()->where('status', 'to_enter')->whereNull('withdrawn_at')->count()
                    : 0,
                'jobs' => BoardLists::toCheck($viewer)->count(),
            ];

            return $lines['tasks'] === [] && $lines['sheets'] === 0 && $lines['jobs'] === 0 ? null : $lines;
        });
    }

    /**
     * The viewer's own figures for the current period, as My hours works them out, read once a request; null when
     * work hours cannot work them out (no period yet, a setting missing or malformed), as the lot page's hours do.
     *
     * @return ?array{owed: Owed, left: float, households: list<HouseholdFigures>, period: Period}
     */
    private function current(Contact $viewer): ?array
    {
        $key = "workhours.home-figures.{$viewer->id}";
        $request = request();
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, $this->read($viewer));
        }

        return $request->attributes->get($key);
    }

    /** @return ?array{owed: Owed, left: float, households: list<HouseholdFigures>, period: Period} */
    private function read(Contact $viewer): ?array
    {
        try {
            // Today as My hours takes it, so the two show the same period.
            $period = $this->calendar->containing(CarbonImmutable::now()->startOfDay());
            $figures = $this->figures->for($viewer, $period);

            return ['owed' => $figures['owed'], 'left' => $figures['left'], 'households' => $figures['households'], 'period' => $period];
        } catch (MissingPolicySetting|NoPeriodBefore|UnexpectedValueException $e) {
            // Left out of the page, but a malformed setting still reaches the log.
            if ($e instanceof UnexpectedValueException) {
                report($e);
            }

            return null;
        }
    }

    /** @return list<array{group: Group, count: int}> in tree order, as the join requests are */
    private function tasksByGroup(Contact $viewer): array
    {
        $tasks = $this->tasksToApprove->for($viewer)->groupBy(fn (Task $task) => $task->project->group_id);
        $groups = $tasks->map(fn ($groupTasks) => $groupTasks->first()->project->group);

        $lines = [];
        foreach (Groups::inTreeOrder($groups) as $group) {
            $lines[] = ['group' => $group, 'count' => $tasks[$group->id]->count()];
        }

        return $lines;
    }
}
