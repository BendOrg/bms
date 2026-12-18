<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\Groups\Tree\GroupTree;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Reports\HoursByGroup;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

// Work hours by Bend's tree (#371): hours add up into the focus group and the committee as the tree stands today.

beforeEach(function () {
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function hbHours(Group $group, float $hours, string $project = 'Pump shed'): void
{
    $person = Contact::factory()->create();
    $project = Project::query()->where('group_id', $group->id)->where('name', $project)->first()
        ?? Project::factory()->create(['group_id' => $group->id, 'name' => $project]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'hours' => $hours, 'work_date' => '2027-01-10']);
}

function hbPeriod(): Period
{
    return Period::containing(CarbonImmutable::parse('2027-01-01'), 6, [1, 7]);
}

it('adds each focus group\'s teams into its total, and the committee\'s teams into its', function () {
    $cc = GroupsFixture::committee();
    $befg = GroupsFixture::focusGroup('Built Environment');
    $greywater = GroupsFixture::team('Greywater', $befg);
    $fire = GroupsFixture::team('Fire', $befg);
    $finance = GroupsFixture::team('Finance Team', $cc);
    hbHours($befg, 2, 'Plans');
    hbHours($greywater, 3);
    hbHours($fire, 1);
    hbHours($finance, 4);

    $list = HoursByGroup::for(hbPeriod());
    $rows = collect($list)->keyBy('group');

    expect($rows['Built Environment']['total']->toFloat())->toBe(6.0)
        ->and($rows['Built Environment']['own']->toFloat())->toBe(2.0)
        ->and($rows['Built Environment']['depth'])->toBe(1)
        ->and($rows['Built Environment › Greywater']['depth'])->toBe(2)
        ->and($rows['Built Environment › Greywater']['total']->toFloat())->toBe(3.0)
        ->and($rows['Coordination Committee']['total']->toFloat())->toBe(4.0)
        ->and($rows['Coordination Committee']['own']->toFloat())->toBe(0.0)
        ->and($rows['Coordination Committee']['depth'])->toBe(0)
        ->and($rows['Coordination Committee › Finance Team']['depth'])->toBe(1)
        ->and(array_column($list, 'group'))->toBe([
            'Coordination Committee', 'Coordination Committee › Finance Team',
            'Built Environment', 'Built Environment › Fire', 'Built Environment › Greywater',
        ]);
});

it('lists a moved team\'s past hours under the focus group it sits in today', function () {
    $befg = GroupsFixture::focusGroup('Built Environment');
    $land = GroupsFixture::focusGroup('Land');
    $greywater = GroupsFixture::team('Greywater', $befg);
    hbHours($greywater, 3);

    app(GroupTree::class)->move($greywater, $land->id);

    $rows = collect(HoursByGroup::for(hbPeriod()))->keyBy('group');
    expect($rows)->toHaveKeys(['Land', 'Land › Greywater'])->not->toHaveKey('Built Environment')
        ->and($rows['Land']['total']->toFloat())->toBe(3.0);
});

it('shows the summary in tree order with each group\'s own and total hours', function () {
    $befg = GroupsFixture::focusGroup('Built Environment');
    hbHours(GroupsFixture::team('Greywater', $befg), 3);

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get('/work-hours/periods/2027-01-01/summary')
        ->assertOk()->assertSeeInOrder(['Hours done by group', 'Built Environment', '3', 'Built Environment › Greywater', '3']);
});

it('lists groups in tree order: committee, its teams, then each focus group with its teams', function () {
    $cc = GroupsFixture::committee();
    $zed = GroupsFixture::focusGroup('Zed');
    $land = GroupsFixture::focusGroup('Land');
    $zTeam = GroupsFixture::team('Ants', $zed);
    $lTeam = GroupsFixture::team('Bees', $land);
    $ccTeam = GroupsFixture::team('Zebra', $cc);
    $ccTeam2 = GroupsFixture::team('Admin', $cc);

    expect(app(Groups::class)->currentInTreeOrder()->pluck('name')->all())
        ->toBe(['Coordination Committee', 'Admin', 'Zebra', 'Land', 'Bees', 'Zed', 'Ants'])
        ->and($zTeam->id.$lTeam->id.$ccTeam2->id)->not->toBeEmpty();
});

it('does not offer the Coordination Committee as a place to post a job, and lists the rest in tree order', function () {
    $cc = GroupsFixture::committee();
    $befg = GroupsFixture::focusGroup('Built Environment');
    GroupsFixture::team('Greywater', $befg);
    GroupsFixture::team('Finance Team', $cc);
    $resident = GroupsFixture::resident();

    $response = $this->actingAs($resident)->get('/work-hours/board')->assertOk();
    $response->assertDontSee('value="group:'.$cc->id.'"', false)
        ->assertSee('Coordination Committee › Finance Team: General jobs')
        ->assertDontSee('Coordination Committee: General jobs')
        ->assertSeeInOrder(['Coordination Committee › Finance Team: General jobs', 'Built Environment: General jobs', 'Built Environment › Greywater: General jobs']);
});

it('lists the paper sheet\'s task codes and the record form\'s projects in tree order', function () {
    $cc = GroupsFixture::committee();
    $land = GroupsFixture::focusGroup('Land');
    $beta = GroupsFixture::focusGroup('Alpha focus');
    hbHours(GroupsFixture::team('Gamma', $land), 1);
    hbHours(GroupsFixture::team('Delta', $beta), 1);
    hbHours(GroupsFixture::team('Zulu', $cc), 1);
    $resident = GroupsFixture::resident();
    $order = ['Coordination Committee › Zulu', 'Alpha focus › Delta', 'Land › Gamma'];

    $this->actingAs($resident)->get('/work-hours/paper/print')->assertOk()->assertSeeInOrder($order);
    $this->actingAs($resident)->get('/work-hours/record')->assertOk()->assertSeeInOrder($order);
});
