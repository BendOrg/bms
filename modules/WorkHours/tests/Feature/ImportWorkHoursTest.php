<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Import\ImportReport;
use Modules\Core\Import\ImportRun;
use Modules\Core\Import\OldBmsData;
use Modules\Core\Import\PeopleImporter;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Register\Import\RegisterImporter;
use Modules\WorkHours\Import\WorkHoursImporter;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;
use Tests\Support\GroupsFixture;
use Tests\Support\OldBmsFixture;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    // The import runs after the old BMS closed its last full half-year: July to December 2026 is still open.
    $this->travelTo('2026-12-28 10:00:00');
});

/** The rules from 1 July 2016, the start of the earliest old period, with billing on unless said. */
function iwhRules(string $billing = 'yes'): void
{
    WorkHoursRulesFixture::save(['wh.billing_on' => $billing], '2016-07-01');
}

/** People, register and work hours checked, as the command checks them before a write. */
function iwhCheck(array $edits = []): ImportReport
{
    $data = new OldBmsData(OldBmsFixture::folder($edits));
    $report = new ImportReport;
    (new PeopleImporter)->check($data, $report);
    (new RegisterImporter)->check($data, $report);
    app(WorkHoursImporter::class)->check($data, $report);

    return $report;
}

/**
 * People, register and work hours: checked first, written only when the check found no problem.
 *
 * @return array{0: ImportRun, 1: ImportReport, 2: ImportReport}
 */
function iwhWrite(array $edits = []): array
{
    $data = new OldBmsData(OldBmsFixture::folder($edits));
    $check = new ImportReport;
    (new PeopleImporter)->check($data, $check);
    (new RegisterImporter)->check($data, $check);
    app(WorkHoursImporter::class)->check($data, $check);
    expect($check->problems())->toBe([]);

    $run = new ImportRun(Contact::factory()->systemAdmin()->create(['email' => 'admin@example.test']), StarterGroups::ensure(StarterGroups::RESIDENTS));
    $report = new ImportReport;
    (new PeopleImporter)->write($data, $report, $run);
    (new RegisterImporter)->write($data, $report, $run);
    app(WorkHoursImporter::class)->write($data, $report, $run);

    return [$run, $report, $check];
}

/** The current group of that name under that parent (null: the top). */
function iwhGroup(string $name, ?Group $parent): Group
{
    return Group::query()->whereNull('withdrawn_at')->where('name', $name)
        ->where('parent_id', $parent?->id)->sole();
}

function iwhTask(Group $group, string $project, string $task): Task
{
    $project = Project::query()->where('group_id', $group->id)->where('name', $project)->sole();

    return Task::query()->where('project_id', $project->id)->where('name', $task)->sole();
}

it('builds the tree under the committee, with a task called General nowhere', function () {
    iwhRules();
    [$run, $report, $check] = iwhWrite();

    expect($check->warnings())->toContain('There is no Coordination Committee yet: the import adds one, named "Coordination Committee", and puts the focus groups under it.');

    $committee = Group::query()->where('kind', 'committee')->sole();
    expect($committee->name)->toBe('Coordination Committee');
    $maintenance = iwhGroup('Maintenance', $committee);
    $gardens = iwhGroup('Gardens', $maintenance);
    $meetings = iwhGroup('Meetings', $committee);
    $old = iwhGroup('Uncategorised', $committee);
    expect([$maintenance->kind, $gardens->kind, $meetings->kind, $old->kind])->toBe(['focus_group', 'team', 'focus_group', 'focus_group']);

    $pruning = iwhTask($gardens, 'Orchard', 'Pruning');
    expect($pruning->status)->toBe(TaskStatus::Listed)
        ->and($pruning->added_by)->toBe($run->by->id)
        ->and($pruning->approved_by)->toBe($run->by->id)
        ->and($pruning->approved_at)->not->toBeNull()
        ->and($pruning->is_board)->toBeFalse();

    // Sixteen descriptions above task level, one of them twice, and the task Pruning.
    expect(Task::query()->where('name', 'General')->exists())->toBeFalse();
    expect(Project::query()->count())->toBe(5)
        ->and(Task::query()->count())->toBe(17)
        ->and(Project::query()->whereNotNull('completed_at')->exists())->toBeFalse();
    expect($report->counts())->toMatchArray(['groups' => 5, 'projects' => 5, 'tasks' => 17]);
});

/** A top-level category named as the committee, with a team and a project under it, and an entry on each end. */
function iwhCommitteeCategory(string $title): array
{
    return [
        'work_categories' => function (array $rows) use ($title) {
            $rows[] = ['id' => '6', 'parent_id' => null, 'title' => $title, 'description' => null];
            $rows[] = ['id' => '7', 'parent_id' => '6', 'title' => 'Secretarial Duties', 'description' => null];
            $rows[] = ['id' => '8', 'parent_id' => '7', 'title' => 'Minutes', 'description' => null];

            return $rows;
        },
        'work_entries' => function (array $rows) {
            $rows[0]['category_id'] = '6';
            $rows[1]['category_id'] = '8';

            return $rows;
        },
    ];
}

it('takes a top-level category named as the committee for the committee itself', function () {
    iwhRules();
    [, , $check] = iwhWrite(iwhCommitteeCategory('Coordination Committee'));

    $committee = Group::query()->where('kind', 'committee')->sole();
    expect(Group::query()->where('kind', 'focus_group')->where('name', 'Coordination Committee')->exists())->toBeFalse();

    // Its sub-categories are teams directly under the committee.
    $secretarial = iwhGroup('Secretarial Duties', $committee);
    expect($secretarial->kind)->toBe('team')
        ->and(Entry::query()->where('note', 'Mulching')->sole()->task_id)->toBe(iwhTask($secretarial, 'Minutes', 'Mulching')->id);

    // The committee holds no projects: what was filed on it goes to its team General.
    $general = iwhGroup('General', $committee);
    expect($general->kind)->toBe('team')
        ->and(Entry::query()->where('note', 'Weeding the front beds')->sole()->task_id)->toBe(iwhTask($general, 'General', 'Weeding the front beds')->id)
        ->and(Project::query()->where('group_id', $committee->id)->exists())->toBeFalse();

    expect($check->warnings())->toContain('work_categories.csv category 6 "Coordination Committee" is the Coordination Committee itself: its sub-categories become teams under it, and what was filed on it goes to its team "General".');
});

it('takes a top-level category for the committee already there, in any case', function () {
    iwhRules();
    $committee = GroupsFixture::committee();
    [, , $check] = iwhWrite(iwhCommitteeCategory('coordination committee'));

    expect(Group::query()->where('kind', 'committee')->sole()->is($committee))->toBeTrue()
        ->and(iwhGroup('Secretarial Duties', $committee)->kind)->toBe('team')
        ->and(Group::query()->where('kind', 'focus_group')->where('name', 'coordination committee')->exists())->toBeFalse()
        ->and($check->problems())->toBe([])
        ->and($check->warnings())->toContain('work_categories.csv category 6 "coordination committee" is the Coordination Committee itself: its sub-categories become teams under it, and what was filed on it goes to its team "General".');
});

it('reuses a group of the same name already there', function () {
    iwhRules();
    $maintenance = GroupsFixture::focusGroup('Maintenance');

    [, $report, $check] = iwhWrite();

    expect(implode(' ', $check->warnings()))->not->toContain('Coordination Committee yet');
    expect(Group::query()->where('name', 'Maintenance')->count())->toBe(1)
        ->and(iwhGroup('Gardens', $maintenance)->kind)->toBe('team')
        ->and(Group::query()->where('kind', 'committee')->count())->toBe(1);
    expect($report->counts())->toMatchArray(['groups' => 3]);
});

it('refuses a top-level category whose name a team under the committee already has', function () {
    iwhRules();
    GroupsFixture::team('Meetings', GroupsFixture::committee());

    expect(iwhCheck()->problems())->toContain('work_categories.csv category 5 "Meetings" would be a focus group under the Coordination Committee, but a team there already has that name. Rename one of them first.');
});

it('reuses a focus group whose name differs only in accents, as the database compares names', function () {
    iwhRules();
    $meetings = GroupsFixture::focusGroup('Méetings');

    [, $report] = iwhWrite();

    expect(Group::query()->whereNull('withdrawn_at')->where('parent_id', $meetings->parent_id)->where('kind', 'focus_group')->pluck('name')->all())
        ->toContain('Méetings')->not->toContain('Meetings')
        ->and(iwhTask($meetings, 'General', 'Committee meeting'))->toBeInstanceOf(Task::class);
    expect($report->counts())->toMatchArray(['groups' => 3]);
});

it('refuses a top-level category whose name differs only in accents from a team under the committee', function () {
    iwhRules();
    GroupsFixture::team('Méetings', GroupsFixture::committee());

    expect(iwhCheck()->problems())->toContain('work_categories.csv category 5 "Meetings" would be a focus group under the Coordination Committee, but a team there already has that name. Rename one of them first.');
});

it('places two categories whose names differ only in accents under one group', function () {
    iwhRules();
    [, $report] = iwhWrite(['work_categories' => function (array $rows) {
        $rows[] = ['id' => '6', 'parent_id' => null, 'title' => 'Méetings', 'description' => null];

        return $rows;
    }]);

    $committee = Group::query()->where('kind', 'committee')->sole();
    expect(Group::query()->whereNull('withdrawn_at')->where('parent_id', $committee->id)->where('kind', 'focus_group')->count())->toBe(3);
    expect($report->counts())->toMatchArray(['groups' => 5]);
});

it('imports entries with worker, credit, task, entered-by and cut notes', function () {
    iwhRules();
    [$run, $report, $check] = iwhWrite([
        'work_entries' => function (array $rows) {
            $rows[1]['creator_id'] = '99';
            $rows[] = ['id' => '21', 'workperiod_id' => '3', 'user_id' => '1', 'attributed_user_id' => '1', 'household_id' => '1', 'd_date' => '2026-12-01', 'hours' => '0', 'description' => 'Nothing', 'category_id' => '2', 'creator_id' => '1'];

            return $rows;
        },
    ]);

    $anna = $run->find('user', 1);
    $ben = $run->find('user', 2);
    $cara = $run->find('user', 3);
    $committee = Group::query()->where('kind', 'committee')->sole();
    $maintenance = iwhGroup('Maintenance', $committee);
    $gardens = iwhGroup('Gardens', $maintenance);

    expect(Entry::query()->count())->toBe(20)
        ->and($report->counts())->toMatchArray(['work entries' => 20]);

    $first = Entry::query()->where('note', 'Weeding the front beds')->sole();
    expect($first->worker_contact_id)->toBe($anna->id)
        ->and($first->credit_contact_id)->toBe($anna->id)
        ->and($first->task_id)->toBe(iwhTask($gardens, 'General', 'Weeding the front beds')->id)
        ->and($first->work_date->toDateString())->toBe('2016-07-10')
        ->and($first->hours)->toBe(3.5)
        ->and($first->entered_by)->toBe($anna->id)
        ->and($first->count_in_period)->toBeNull();

    // The creator was not imported: the person running the import entered it.
    expect(Entry::query()->where('note', 'Mulching')->sole()->entered_by)->toBe($run->by->id);
    // No attributed user: the worker is credited.
    $helped = Entry::query()->where('note', 'Helped a neighbour')->sole();
    expect($helped->worker_contact_id)->toBe($cara->id)->and($helped->credit_contact_id)->toBe($cara->id);
    expect(Entry::query()->where('note', 'Pruning roses')->sole()->task_id)->toBe(iwhTask($gardens, 'Orchard', 'Pruning')->id)
        ->and(Entry::query()->where('note', 'Odd job')->sole()->task_id)->toBe(iwhTask(iwhGroup('Uncategorised', $committee), 'General', 'Odd job')->id)
        ->and(Entry::query()->where('note', 'Committee meeting')->where('worker_contact_id', $ben->id)->sole()->task_id)
        ->toBe(iwhTask(iwhGroup('Meetings', $committee), 'General', 'Committee meeting')->id);

    $long = Entry::query()->where('note', 'like', 'Long description%')->sole();
    expect(mb_strlen($long->note))->toBe(255)->and($long->note)->toEndWith('…');

    expect($check->warnings())->toContain('1 entry in work_entries.csv is filed under an old period that does not hold its date: it counts in the period of its date.')
        ->toContain('1 note in work_entries.csv is longer than 255 characters and is cut.')
        ->toContain('1 description in work_entries.csv is longer than the 160 characters of a task name: the name is cut, and the note keeps the rest.')
        ->toContain('1 entry in work_entries.csv has hours of 0 or less and is left out.');
});

it('turns a description into a finished task and puts the hours on it', function () {
    iwhRules();
    [$run] = iwhWrite();
    $gardens = iwhGroup('Gardens', iwhGroup('Maintenance', Group::query()->where('kind', 'committee')->sole()));

    $task = iwhTask($gardens, 'Orchard', 'Orchard netting');
    expect($task->status)->toBe(TaskStatus::Closed)
        ->and($task->closed_by)->toBe($run->by->id)
        ->and($task->closed_at)->not->toBeNull()
        ->and($task->approved_by)->toBe($run->by->id)
        ->and($task->approved_at)->not->toBeNull()
        ->and($task->is_board)->toBeFalse()
        // The words are the worker's, so the trail's copy of them goes when that person's data is removed.
        ->and($task->added_by)->toBe($run->find('user', 5)->id)
        ->and($task->counts())->toBeTrue();
    expect($task->entries()->sole()->note)->toBe('Orchard netting');

    // Nobody can record on a finished task; its project stays open for new ones.
    expect(Task::query()->open()->pluck('name')->all())->toBe(['Pruning'])
        ->and($task->project->completed_at)->toBeNull();
});

it('puts entries with the same words in the same project on one task', function () {
    iwhRules();
    [$run] = iwhWrite(['work_entries' => function (array $rows) {
        $rows[0]['description'] = 'Weeding';
        $rows[1]['description'] = '  weeding. ';
        $rows[8]['description'] = "WEEDING\nagain";
        $rows[15]['description'] = 'Weeding';

        return $rows;
    }]);
    $gardens = iwhGroup('Gardens', iwhGroup('Maintenance', Group::query()->where('kind', 'committee')->sole()));

    // Entry 12 says Weeding too. The first spelling names the task; each entry keeps its own words.
    $weeding = iwhTask($gardens, 'General', 'Weeding');
    expect($weeding->entries()->orderBy('id')->pluck('note')->all())->toBe(['Weeding', 'weeding.', 'Weeding'])
        ->and($weeding->added_by)->toBe($run->find('user', 1)->id)
        ->and(iwhTask($gardens, 'General', 'WEEDING again')->entries()->count())->toBe(1)
        // The same words in another project are another task.
        ->and(iwhTask($gardens, 'Orchard', 'Weeding')->entries()->count())->toBe(1);
});

it('puts entries that say nothing on a finished task No description', function () {
    iwhRules();
    [$run] = iwhWrite(['work_entries' => function (array $rows) {
        $rows[0]['description'] = null;
        $rows[1]['description'] = '  ';
        $rows[8]['description'] = '-';

        return $rows;
    }]);
    $gardens = iwhGroup('Gardens', iwhGroup('Maintenance', Group::query()->where('kind', 'committee')->sole()));

    $task = iwhTask($gardens, 'General', 'No description');
    expect($task->status)->toBe(TaskStatus::Closed)
        ->and($task->added_by)->toBe($run->by->id)
        ->and($task->entries()->orderBy('id')->pluck('note')->all())->toBe([null, null, '-']);
});

it('leaves an open task of the same name, set up by hand, alone', function () {
    iwhRules();
    $gardens = GroupsFixture::team('Gardens', GroupsFixture::focusGroup('Maintenance'));
    $project = Project::factory()->create(['group_id' => $gardens->id, 'name' => 'Orchard']);
    $open = Task::factory()->create(['project_id' => $project->id, 'name' => 'Orchard netting']);

    iwhWrite();

    expect($open->fresh()->status)->toBe(TaskStatus::Listed)
        ->and($open->entries()->exists())->toBeFalse()
        ->and(Task::query()->where('project_id', $project->id)->where('name', 'Orchard netting')->where('status', TaskStatus::Closed)->sole()->entries()->count())->toBe(1);
});

it('cuts a description too long for a task name and keeps it in the note', function () {
    iwhRules();
    iwhWrite();

    $entry = Entry::query()->where('note', 'like', 'Long description%')->sole();
    expect(mb_strlen($entry->task->name))->toBe(160)->and($entry->task->name)->toEndWith('…')
        ->and(mb_strlen($entry->note))->toBe(255);
});

it('leaves out an entry with no date, with one warning, and refuses a date that is not a date', function () {
    iwhRules();
    $noDate = ['work_entries' => function (array $rows) {
        $rows[0]['d_date'] = null;
        $rows[1]['d_date'] = '';
        $rows[1]['workperiod_id'] = null;

        return $rows;
    }];

    $report = iwhCheck(['work_entries' => function (array $rows) {
        $rows[0]['d_date'] = '2016-13-45';

        return $rows;
    }]);
    expect($report->problems())->toContain('work_entries.csv entry 1 has a date that is not a date: 2016-13-45.');

    $report = iwhCheck($noDate);
    expect($report->problems())->toBe([])
        ->and($report->warnings())->toContain('2 entries in work_entries.csv have no date and are left out.');

    iwhWrite($noDate);
    expect(Entry::query()->whereIn('note', ['Weeding the front beds', 'Mulching'])->exists())->toBeFalse()
        ->and(Entry::query()->where('note', 'Helped a neighbour')->exists())->toBeTrue();
});

it('a child gets an Old BMS exemption for their stay', function () {
    iwhRules();
    [$run, $report] = iwhWrite();

    // Dan (does_workhours 0) lives in household 1 from 1 July 2016 with no end; nobody else is exempt.
    $exemption = Exemption::query()->sole();
    expect($exemption->contact_id)->toBe($run->find('user', 4)->id)
        ->and($exemption->share)->toBe(1.0)
        ->and($exemption->decision_ref)->toBe('Old BMS')
        ->and($exemption->from_date->toDateString())->toBe('2016-07-01')
        ->and($exemption->to_date)->toBeNull();
    expect($report->counts())->toMatchArray(['exemptions' => 1]);
});

it('an exemption ends on the last day of the stay', function () {
    iwhRules();
    [$run] = iwhWrite([
        'occupants' => function (array $rows) {
            $rows[3]['does_workhours'] = '0';

            return $rows;
        },
    ]);

    // The old end is the last day, and so is an exemption's: copied as it is (the stay's moved_out gains a day).
    $eve = Exemption::query()->where('contact_id', $run->find('user', 5)->id)->sole();
    expect($eve->from_date->toDateString())->toBe('2016-07-01')
        ->and($eve->to_date->toDateString())->toBe('2018-05-31');
});

it('marks the two closed half-years billed and leaves July to December 2026 open', function () {
    iwhRules();
    Mail::fake();
    Queue::fake();
    [$run, $report] = iwhWrite();

    $bills = PeriodBill::query()->current()->orderBy('period_start')->get();
    expect($bills->map(fn (PeriodBill $b) => [$b->period_start->toDateString(), $b->period_end->toDateString()])->all())
        ->toBe([['2016-07-01', '2016-12-31'], ['2017-01-01', '2017-06-30']])
        ->and($bills->pluck('billed_by')->unique()->all())->toBe([$run->by->id])
        ->and($report->counts())->toMatchArray(['periods marked billed' => 2]);
    Mail::assertNothingOutgoing();
    Queue::assertNothingPushed();
});

it('lists on the check each period it will mark billed', function () {
    iwhRules();
    $warnings = iwhCheck()->warnings();

    expect(array_values(array_filter($warnings, fn (string $w) => str_contains($w, 'marked billed'))))->toBe([
        'The period Jul 2016 – Dec 2016 will be marked billed, as the old periods in it are closed.',
        'The period Jan 2017 – Jun 2017 will be marked billed, as the old periods in it are closed.',
    ]);
});

it('warns of an old period that is not one new period and of hours that differ from the policy', function () {
    iwhRules();
    $report = iwhCheck([
        'work_periods' => function (array $rows) {
            $rows[0]['d_end'] = '2016-09-30';

            return $rows;
        },
    ]);

    expect($report->problems())->toBe([])
        ->and($report->warnings())->toContain('work_periods.csv period 1 (2016-07-01 to 2016-09-30) is not exactly one new period: its entries count in the new periods that hold their dates.')
        ->toContain('work_periods.csv period 2 (2017-01-01 to 2017-06-30) owed 4 hours a month, 24 a period, but the policy owes 20 a period: the new figures for Jan 2017 – Jun 2017 differ from the old BMS.');
});

it('an entry before the first policy version is a problem', function () {
    iwhRules();
    $report = iwhCheck([
        'work_entries' => function (array $rows) {
            $rows[0]['d_date'] = '2016-06-15';

            return $rows;
        },
    ]);

    expect($report->problems())->toContain('1 entry in work_entries.csv is dated before the first Work Contributions Policy version (the earliest on 2016-06-15). Give the first version an earlier "in effect from" date.');
});

it('billing switched off is a problem when a period would be marked', function () {
    iwhRules('no');

    expect(iwhCheck()->problems())->toBe([
        'Billing is switched off for the period Jul 2016 – Dec 2016, which the closed old periods would mark billed. Switch billing on for it in the Work Contributions Policy first.',
        'Billing is switched off for the period Jan 2017 – Jun 2017, which the closed old periods would mark billed. Switch billing on for it in the Work Contributions Policy first.',
    ]);
});

it('refuses entries already in work hours and references that are not in their files', function () {
    iwhRules();
    Entry::factory()->create();

    $problems = iwhCheck([
        'work_entries' => function (array $rows) {
            $rows[0]['user_id'] = '98';
            $rows[1]['attributed_user_id'] = '97';
            $rows[2]['category_id'] = '96';
            $rows[3]['workperiod_id'] = '95';

            return $rows;
        },
    ])->problems();

    expect($problems)->toContain('Work hours already holds entries. The import needs a work hours with no entries.')
        ->toContain('work_entries.csv entry 1 names user 98, who is not in people.csv.')
        ->toContain('work_entries.csv entry 2 names attributed user 97, who is not in people.csv.')
        ->toContain('work_entries.csv entry 3 names category 96, which is not in work_categories.csv.')
        ->toContain('work_entries.csv entry 4 names work period 95, which is not in work_periods.csv.');
});

it('an entry of a group user, which the import leaves out, is a problem', function () {
    iwhRules();

    $problems = iwhCheck([
        'work_entries' => function (array $rows) {
            $rows[0]['user_id'] = '6';
            $rows[1]['attributed_user_id'] = '6';

            return $rows;
        },
    ])->problems();

    expect($problems)->toContain('work_entries.csv entry 1 names group user 6, which the import leaves out (in the old BMS it was an access group).')
        ->toContain('work_entries.csv entry 2 names attributed group user 6, which the import leaves out (in the old BMS it was an access group).');
});

it('records the work hours deal of an imported organisation from the first period on, before the periods are billed (#449)', function () {
    iwhRules();
    [$run, $report] = iwhWrite([
        'occupants' => fn (array $rows) => array_values(array_filter($rows, fn (array $r) => $r['user_id'] !== '4')),
    ]);

    $deal = OrgDeal::query()->sole();
    expect($deal->contact_id)->toBe($run->find('user', 4)->id)
        ->and($deal->from_date->toDateString())->toBe('2016-07-01')
        ->and($deal->pools)->toBeTrue()
        ->and($deal->created_by)->toBe($run->by->id)
        ->and($report->counts())->toMatchArray(['work hours deals' => 1, 'periods marked billed' => 2]);
});

it('records no deal when no owner came in as an organisation (#449)', function () {
    iwhRules();
    iwhWrite();

    expect(OrgDeal::query()->count())->toBe(0);
});

it('records no deal for an organisation whose lot is not marked is_chl (#451)', function () {
    iwhRules();
    [$run] = iwhWrite(['people' => fn (array $rows) => array_map(fn (array $r) => $r['id'] === '7' ? ['last_name' => null] + $r : $r, $rows)]);

    expect($run->find('user', 7)->fresh()->isOrganisation())->toBeTrue()->and(OrgDeal::query()->count())->toBe(0);
});
