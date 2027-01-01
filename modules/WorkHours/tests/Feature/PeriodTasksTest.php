<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Reports\HoursByGroup;
use Modules\WorkHours\Reports\PeriodTasks;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function ptHours(Task $task, float $hours, string $date = '2027-01-10'): Entry
{
    $person = Contact::factory()->create();

    return Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'hours' => $hours, 'work_date' => $date]);
}

/** @return array{Task, Task, Task} a team task (6 h, 2 entries) under Gardens, a group task (2 h) under Hall, another (1 h) under Hall */
function ptScene(): array
{
    $gardens = Group::factory()->create(['name' => 'Gardens']);
    $hall = Group::factory()->create(['name' => 'Hall']);
    $team = Group::factory()->create(['name' => 'Orchard crew', 'kind' => 'team', 'parent_id' => $gardens->id]);
    $prune = Task::factory()->create(['name' => 'Prune', 'project_id' => Project::factory()->create(['group_id' => $team->id, 'name' => 'Trees'])->id]);
    $paint = Task::factory()->create(['name' => 'Paint', 'project_id' => Project::factory()->create(['group_id' => $hall->id, 'name' => 'Roof'])->id]);
    $sweep = Task::factory()->create(['name' => 'Sweep', 'project_id' => $paint->project_id]);
    ptHours($prune, 4);
    ptHours($prune, 2);
    ptHours($paint, 2);
    ptHours($sweep, 1);

    return [$prune, $paint, $sweep];
}

it('lists every task with hours this period under its focus group, the groups with most hours first', function () {
    [$prune, $paint, $sweep] = ptScene();

    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create())->get('/work-hours/periods/2027-01-01/tasks')
        ->assertOk()
        ->assertSeeInOrder(['Gardens', '6', 'Orchard crew › Trees', 'Prune', '6', '2', 'Hall', '3', 'Roof', 'Paint', '2', '1', 'Roof', 'Sweep', '1', '1'])
        // Each row starts below its heading: the heading's name is not repeated (#417).
        ->assertDontSee('Gardens › Orchard crew')->assertDontSee('Hall › Roof')
        ->assertSee('href="/work-hours/periods/2027-01-01/tasks/'.$prune->id.'"', false);

    $heads = PeriodTasks::for(app(PeriodCalendar::class)->fromKey('2027-01-01'));
    expect(array_column($heads, 'head'))->toBe(['Gardens', 'Hall'])
        ->and($heads[0]['tasks'][0]['entries'])->toBe(2)
        ->and($heads[1]['tasks'][0]['task']->id)->toBe($paint->id)
        ->and($heads[1]['tasks'][1]['task']->id)->toBe($sweep->id);
});

it('lists a group\'s tasks alphabetically, whatever the case and the hours (#461)', function () {
    [, $paint] = ptScene();
    $hall = $paint->project->group;
    $crew = Group::factory()->create(['name' => 'Kitchen crew', 'kind' => 'team', 'parent_id' => $hall->id]);
    $task = fn (string $project, string $name, Group $group) => Task::factory()->create(['name' => $name, 'project_id' => Project::query()->firstWhere(['name' => $project, 'group_id' => $group->id])->id ?? Project::factory()->create(['group_id' => $group->id, 'name' => $project])->id]);
    foreach ([['Roof', 'patch the gutter', $hall, 9], ['General jobs', 'Zips', $hall, 1], ['General', 'tidy', $hall, 1], ['General', 'Answer mail', $hall, 1], ['Bench', 'Oil', $crew, 1]] as [$project, $name, $group, $hours]) {
        ptHours($task($project, $name, $group), $hours);
    }

    $heads = collect(PeriodTasks::for(app(PeriodCalendar::class)->fromKey('2027-01-01')))->keyBy('head');
    expect(array_column($heads['Hall']['tasks'], 'path'))->toBe([
        'General › Answer mail', 'General › tidy', 'General jobs › Zips', 'Kitchen crew › Bench › Oil', 'Roof › Paint', 'Roof › patch the gutter', 'Roof › Sweep',
    ]);
});

it('folds each group, with its hours and tasks beside the name (#458)', function () {
    [, $paint] = ptScene();
    $hall = $paint->project->group_id;

    $html = $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create())->get('/work-hours/periods/2027-01-01/tasks')->assertOk()
        ->assertSeeInOrder(['Open all', 'Gardens', '6 h, 1 task', 'Hall', '3 h, 2 tasks'])->getContent();
    expect($html)->toMatch('/<details data-section\s[^>]*id="group-'.$hall.'"/')
        ->and($html)->not->toMatch('/<details data-section open/');
});

it('leaves out withdrawn entries and entries of another period', function () {
    [$prune] = ptScene();
    ptHours($prune, 40, '2026-12-10');
    $gone = ptHours($prune, 30);
    $gone->withdrawn_at = now();
    $gone->withdrawal_reason = 'Entered twice';
    $gone->save();

    $heads = PeriodTasks::for(app(PeriodCalendar::class)->fromKey('2027-01-01'));
    expect($heads[0]['total']->toFloat())->toBe(6.0)
        ->and($heads[0]['tasks'][0]['entries'])->toBe(2);
});

it('shows only to those who see the period pages', function () {
    ptScene();

    $this->actingAs(Contact::factory()->inGroup('residents')->create())->get('/work-hours/periods/2027-01-01/tasks')->assertForbidden();
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/work-hours/periods/2027-01-01/tasks')->assertOk();
});

it('has the period picker', function () {
    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create())->get('/work-hours/periods/2027-01-01/tasks')
        ->assertOk()
        ->assertSee('name="to" value="tasks"', false);
});

it('is linked back to from the entries page', function () {
    [$prune] = ptScene();

    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create())->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)
        ->assertOk()
        // Back to its group, which opens (#458).
        ->assertSee('href="/work-hours/periods/2027-01-01/tasks#group-'.$prune->project->group->parent_id.'"', false);
});

it('leaves out a task whose hours do not count, so its totals agree with the GM summary', function (array $state) {
    [, $paint] = ptScene();
    $paint->forceFill($state)->save();

    $period = app(PeriodCalendar::class)->fromKey('2027-01-01');
    $heads = collect(PeriodTasks::for($period))->mapWithKeys(fn (array $head) => [$head['head'] => $head['total']->toFloat()])->all();
    $summary = collect(HoursByGroup::blocks(HoursByGroup::for($period)))->mapWithKeys(fn (array $block) => [$block['head']['group'] => $block['head']['total']->toFloat()])->all();

    expect($heads)->toBe(['Gardens' => 6.0, 'Hall' => 1.0])->and($heads)->toBe($summary);
})->with([
    'declined' => [['status' => 'declined']],
    'withdrawn' => [['withdrawn_at' => '2027-01-15 10:00:00', 'withdrawal_reason' => 'Made-up reason']],
]);
