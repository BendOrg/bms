<?php

namespace Modules\WorkHours\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\OrgArrangement;
use Modules\WorkHours\Obligations\OrgDeals;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Tasks\TaskStatus;
use RuntimeException;

class WorkHoursSeeder extends Seeder
{
    private Contact $treasurer;

    private Contact $secretary;

    private CarbonImmutable $historyStart;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }

        if (Project::query()->exists()) {
            $this->command?->info('Work hours already has projects; leaving it as it is.');

            return;
        }

        $users = Contact::query()->whereIn('email', ['finance-team@example.test', 'admin-team@example.test'])->get()->keyBy('email');
        foreach (['finance-team', 'admin-team'] as $name) {
            if (! $users->has("{$name}@example.test")) {
                throw new RuntimeException("Run CoreSeeder first: {$name}@example.test is missing.");
            }
        }
        $this->treasurer = $users['finance-team@example.test'];
        $this->secretary = $users['admin-team@example.test'];

        // The committee holds no projects, so the made-up ones sit on a few groups under it; Energy Resilience comes last, and holds the board jobs.
        $order = ['Finance Team', 'Land', 'Social', 'Energy Resilience'];
        $groups = Group::query()->whereNull('withdrawn_at')->where('kind', '!=', 'committee')->whereIn('name', $order)->get()
            ->sortBy(fn (Group $g) => array_search($g->name, $order, true))->values();
        // The child exemptions decide who counts as an adult, so write them and check together:
        // a failed guard rolls them back and leaves nothing half-written.
        $adults = DB::transaction(function () use ($groups) {
            $this->childExemptions();
            $adults = $this->adults();
            if ($groups->isEmpty() || $adults->count() < 6) {
                throw new RuntimeException('Run GroupsSeeder and RegisterSeeder first: there are no groups to hold projects, or the register has too few adults.');
            }

            return $adults;
        });

        $this->settings();
        $this->coopDeal();

        $today = CarbonImmutable::now()->startOfDay();
        $calendar = app(PeriodCalendar::class);
        $current = $calendar->containing($today);
        // With no period before the current one, the made-up history starts with the current period.
        $previous = $calendar->previous($current);

        [$approved, $unapproved] = $this->projectsAndTasks($groups);
        // Hours go on the worker's own groups only (#394), so each worker is a member of a group from the start of the history.
        $this->historyStart = ($previous ?? $current)->start;

        // About half the adults record hours; the other half leave room for the exemption,
        // the paper sheet and the board job taker, and show a shortfall.
        $workers = $adults->values()->filter(fn (Contact $p, int $i) => $i % 2 === 0)->values();
        $others = $adults->values()->filter(fn (Contact $p, int $i) => $i % 2 === 1)->values();

        if ($previous !== null) {
            $this->entries($workers, $approved, $unapproved, $previous->start, $previous->end, 0);
        }
        $this->entries($workers, $approved, $unapproved, $current->start, $today, 1);

        $this->exemption($others[0], ($previous ?? $current)->start);
        $this->paperSheet($others[1], $approved[0], $today, $current->start);
        $this->boardJobs($groups, $others[2], $today, $current->start);
    }

    /** The made-up Work Contributions Policy, the same version CoreSeeder accepts. */
    private function settings(): void
    {
        PolicySeeding::seed('work-contributions');
    }

    /** The made-up housing co-op pools its two lots from the policy's first day (#408). */
    private function coopDeal(): void
    {
        $org = Contact::query()->where('organisation_name', 'Made-up Housing Co-op')->first();
        if ($org === null) {
            return;
        }
        $this->container->make(OrgDeals::class)->add($this->treasurer, $org, CarbonImmutable::parse(PolicySeeding::FROM), OrgArrangement::Deal, 'CC 1 Jul 2016', 'Made-up seed data.');
    }

    /** Current residents without a full exemption running today. */
    private function adults()
    {
        $today = CarbonImmutable::now()->toDateString();

        return Contact::query()
            ->whereNull('withdrawn_at')
            ->whereIn('id', Occupancy::query()->whereNull('moved_out')->whereNull('withdrawn_at')->select('contact_id'))
            ->whereNotIn('id', Exemption::query()
                ->whereNull('withdrawn_at')
                ->where('share', '>=', 1)
                ->where('from_date', '<=', $today)
                ->where(fn ($q) => $q->whereNull('to_date')->orWhere('to_date', '>=', $today))
                ->select('contact_id'))
            ->orderBy('id')
            ->get();
    }

    /** Each current resident a current carer looks after is exempt from the day they moved in. */
    private function childExemptions(): void
    {
        $today = CarbonImmutable::now()->startOfDay();
        $looked = CarerLink::query()->current($today)->pluck('contact_id')->unique();

        foreach (Contact::query()->whereNull('withdrawn_at')->whereIn('id', $looked)->orderBy('id')->get() as $child) {
            $movedIn = Occupancy::query()->where('contact_id', $child->id)->whereNull('moved_out')->whereNull('withdrawn_at')->min('moved_in');
            if ($movedIn === null) {
                continue;
            }

            $exemption = new Exemption;
            $exemption->contact_id = $child->id;
            $exemption->from_date = CarbonImmutable::parse($movedIn)->toDateString();
            $exemption->share = 1;
            $exemption->decision_ref = 'Child';
            $exemption->save();
        }
    }

    /**
     * @return array{0: list<Task>, 1: list<Task>} approved tasks (Bend meetings first) and unapproved ones
     */
    private function projectsAndTasks($groups): array
    {
        $approved = [];
        $unapproved = [];

        foreach ($groups as $g => $group) {
            $names = $g === 0 ? ['Meetings and governance', 'Upkeep'] : ['Upkeep', 'Improvements'];
            foreach ($names as $p => $name) {
                $project = new Project;
                $project->group_id = $group->id;
                $project->name = $name;
                $project->save();

                if ($g === 0 && $p === 0) {
                    $approved[] = $this->task($project, 'Bend meetings', 'Attending and running Bend meetings.', true);
                }
                $approved[] = $this->task($project, "{$name}: regular jobs", 'The usual round of jobs.', true);
                if ($p === 1) {
                    $unapproved[] = $this->task($project, "{$name}: new idea", 'Added by a neighbour; waiting for the group to look at it.', false);
                }
            }
        }

        return [$approved, $unapproved];
    }

    private function task(Project $project, string $name, ?string $scope, bool $approved, bool $board = false): Task
    {
        $task = new Task;
        $task->project_id = $project->id;
        $task->name = $name;
        $task->scope = $scope;
        $task->status = TaskStatus::Listed;
        $task->is_board = $board;
        $task->added_by = $this->secretary->id;
        if ($approved) {
            $task->approved_by = $this->treasurer->id;
            $task->approved_at = now();
        }
        $task->save();

        return $task;
    }

    /**
     * Two lines each for the given people between the dates, on different tasks and, where the
     * span allows, different days, so no day goes near the maximum and nothing looks like a double.
     * Every third person has one line credited to a housemate; the first few put hours on the unapproved tasks.
     */
    private function entries($workers, array $approved, array $unapproved, CarbonImmutable $from, CarbonImmutable $to, int $shift): void
    {
        $span = max(0, (int) $from->diffInDays($to));

        foreach ($workers as $i => $person) {
            for ($k = 0; $k < 2; $k++) {
                $offset = (($i * 5) + ($k * 11) + ($shift * 3)) % ($span + 1);
                $task = $approved[($i + $k + $shift) % count($approved)];
                if ($k === 1 && $shift === 1 && $i < 3) {
                    $task = $unapproved[$i % count($unapproved)];
                }
                $credit = $person;
                if ($k === 0 && $i % 3 === 0) {
                    $credit = $this->housemate($person) ?? $person;
                }

                $this->entry($person, $credit, $task, $from->addDays($offset), 1.5 + (($i + $k) % 4) * 1.5);
            }
        }
    }

    private function entry(Contact $worker, Contact $credit, Task $task, CarbonImmutable $date, float $hours, ?PaperSheet $sheet = null): Entry
    {
        $this->memberOf($worker, (int) $task->project->getAttribute('group_id'));
        $entry = new Entry;
        $entry->worker_contact_id = $worker->id;
        $entry->credit_contact_id = $credit->id;
        $entry->task_id = $task->id;
        $entry->work_date = $date->toDateString();
        $entry->hours = $hours;
        $entry->entered_by = $this->treasurer->id;
        $entry->paper_sheet_id = $sheet?->id;
        $entry->save();

        return $entry;
    }

    /** Makes the worker a member of the group from the start of the made-up history, unless they are one already. */
    private function memberOf(Contact $worker, int $groupId): void
    {
        if (GroupMembership::open()->where('contact_id', $worker->id)->where('group_id', $groupId)->exists()) {
            return;
        }
        $membership = new GroupMembership;
        $membership->contact_id = $worker->id;
        $membership->group_id = $groupId;
        $membership->state = MembershipState::Current;
        $membership->from_date = $this->historyStart->toDateString();
        $membership->accepted_by = $this->secretary->id;
        $membership->accepted_at = now();
        $membership->save();
    }

    /** Another adult (not looked after by a carer) who lives in one of the person's current households. */
    private function housemate(Contact $person): ?Contact
    {
        $households = Occupancy::query()->where('contact_id', $person->id)->whereNull('moved_out')->select('household_id');

        return Contact::query()
            ->whereNull('withdrawn_at')
            ->where('id', '!=', $person->id)
            ->whereNotIn('id', CarerLink::query()->current()->select('contact_id'))
            ->whereIn('id', Occupancy::query()->whereIn('household_id', $households)->whereNull('moved_out')->select('contact_id'))
            ->orderBy('id')
            ->first();
    }

    private function exemption(Contact $person, CarbonImmutable $from): void
    {
        $exemption = new Exemption;
        $exemption->contact_id = $person->id;
        $exemption->from_date = $from->toDateString();
        $exemption->share = 1;
        $exemption->decision_ref = 'CC 3 Mar 2026';
        $exemption->save();
    }

    private function paperSheet(Contact $person, Task $task, CarbonImmutable $today, CarbonImmutable $periodStart): void
    {
        $sheet = new PaperSheet;
        $sheet->ref = 'P-'.$today->year.'-001';
        $sheet->contact_id = $person->id;
        $sheet->received_date = $today->toDateString();
        $sheet->received_by = $this->treasurer->id;
        $sheet->hours_on_sheet = 5;
        $sheet->save();

        $this->entry($person, $person, $task, max($periodStart, $today->subDays(3)), 2, $sheet);
        $this->entry($person, $person, $task, max($periodStart, $today->subDays(1)), 3, $sheet);
    }

    private function boardJobs($groups, Contact $taker, CarbonImmutable $today, CarbonImmutable $periodStart): void
    {
        $project = Project::query()->where('group_id', $groups->last()->id)->orderBy('id')->firstOrFail();

        $open = $this->task($project, 'Clear the leaves from the hall gutters', null, true, true);
        $this->job($open, JobState::Open, 'Ladder is in the shed. Two people would be safest.', 3, $today->addDays(30));

        $task = $this->task($project, 'Repaint the noticeboard', null, true, true);
        $job = $this->job($task, JobState::Taken, 'Paint is in the hall cupboard.', 2, null);
        $job->taken_by_contact_id = $taker->id;
        $job->taken_at = now()->subDays(2);
        $job->save();

        $entry = $this->entry($taker, $taker, $task, max($periodStart, $today->subDays(1)), 2.5);
        $job->state = JobState::Claimed;
        $job->claimed_at = now();
        $job->claim_entry_id = $entry->id;
        $job->save();
    }

    private function job(Task $task, JobState $state, string $details, float $estimate, ?CarbonImmutable $neededBy): BoardJob
    {
        $job = new BoardJob;
        $job->task_id = $task->id;
        $job->state = $state;
        $job->details = $details;
        $job->est_hours = $estimate;
        $job->needed_by = $neededBy?->toDateString();
        $job->posted_by = $this->secretary->id;
        $job->save();

        return $job;
    }
}
