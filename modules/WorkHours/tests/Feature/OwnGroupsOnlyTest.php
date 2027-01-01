<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

// Hours go on the tasks of the worker's own groups only, on the day of the work (#394).

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: Task, 1: Task} a task of Made-up Orchard and one of Made-up Workshop */
function ogTasks(): array
{
    $orchard = Group::factory()->create(['name' => 'Made-up Orchard']);
    $workshop = Group::factory()->create(['name' => 'Made-up Workshop']);

    return [
        Task::factory()->approved()->create(['name' => 'Made-up pruning', 'project_id' => Project::factory()->create(['group_id' => $orchard->id, 'name' => 'Made-up trees'])->id]),
        Task::factory()->approved()->create(['name' => 'Made-up lathe work', 'project_id' => Project::factory()->create(['group_id' => $workshop->id, 'name' => 'Made-up tools'])->id]),
    ];
}

function ogResident(): Contact
{
    $person = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    // A resident lives at Bend, so they can be picked as the worker on a day (#417).
    Occupancy::factory()->create(['contact_id' => $person->id]);

    return $person;
}

it('lists only the tasks and projects of a resident\'s own groups on Record time', function () {
    [$pruning, $lathe] = ogTasks();
    $me = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01');

    $this->actingAs($me)->get('/work-hours/record')->assertOk()
        ->assertSee('Made-up pruning')->assertSee('Made-up trees')
        ->assertDontSee('Made-up lathe work')->assertDontSee('Made-up tools');
});

it('refuses hours on a task of a group the worker is not in, and takes them on their own group\'s', function () {
    [$pruning, $lathe] = ogTasks();
    $me = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01');

    $this->actingAs($me)->post('/work-hours/record', ['task_id' => $lathe->id, 'work_date' => '2027-01-15', 'hours' => '2'])
        ->assertSessionHasErrors(['task_id' => $me->name.' was not a member of Made-up Workshop on that day. If they were, change the start day of the membership on the group\'s page first.']);
    expect(Entry::query()->count())->toBe(0);

    $this->actingAs($me)->post('/work-hours/record', ['task_id' => $pruning->id, 'work_date' => '2027-01-15', 'hours' => '2'])->assertSessionHasNoErrors();
    expect(Entry::query()->sole()->task_id)->toBe($pruning->id);
});

it('counts the membership on the day of the work, not today', function () {
    [$pruning] = ogTasks();
    $joined = GroupsFixture::member($pruning->project->group, ogResident(), '2027-01-10');
    $left = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01', '2027-01-05');

    $this->actingAs($joined)->post('/work-hours/record', ['task_id' => $pruning->id, 'work_date' => '2027-01-09', 'hours' => '1'])->assertSessionHasErrors('task_id');
    $this->actingAs($joined)->post('/work-hours/record', ['task_id' => $pruning->id, 'work_date' => '2027-01-10', 'hours' => '1'])->assertSessionHasNoErrors();

    $this->actingAs($left)->post('/work-hours/record', ['task_id' => $pruning->id, 'work_date' => '2027-01-05', 'hours' => '1'])->assertSessionHasNoErrors();
    $this->actingAs($left)->post('/work-hours/record', ['task_id' => $pruning->id, 'work_date' => '2027-01-06', 'hours' => '1'])->assertSessionHasErrors('task_id');

    expect(Entry::query()->count())->toBe(2);
});

it('refuses a new task in a project of a group the worker is not in', function () {
    [$pruning, $lathe] = ogTasks();
    $me = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01');

    $this->actingAs($me)->post('/work-hours/record', ['project_id' => $lathe->project_id, 'new_task_name' => 'Made-up sharpening', 'work_date' => '2027-01-15', 'hours' => '1'])
        ->assertSessionHasErrors('task_id');
    expect(Task::query()->where('name', 'Made-up sharpening')->exists())->toBeFalse();
});

it('shows a resident in no group where to join one', function () {
    ogTasks();

    $this->actingAs(ogResident())->get('/work-hours/record')->assertOk()
        ->assertSee('You are not a member of any group yet')
        ->assertDontSee('Made-up pruning')->assertDontSee('Made-up lathe work');
});

it('lets someone who records for others see every group, and still checks the worker\'s groups', function () {
    [$pruning, $lathe] = ogTasks();
    $staff = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);
    $worker = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01');

    $this->actingAs($staff)->get('/work-hours/record')->assertOk()->assertSee('Made-up pruning')->assertSee('Made-up lathe work');

    $this->actingAs($staff)->post('/work-hours/record', ['task_id' => $lathe->id, 'worker_contact_id' => $worker->id, 'work_date' => '2027-01-15', 'hours' => '2'])
        ->assertSessionHasErrors('task_id');
    $this->actingAs($staff)->post('/work-hours/record', ['task_id' => $pruning->id, 'worker_contact_id' => $worker->id, 'work_date' => '2027-01-15', 'hours' => '2'])
        ->assertSessionHasNoErrors();
    expect(Entry::query()->sole()->worker_contact_id)->toBe($worker->id);
});

it('lists only the sheet person\'s groups on a paper sheet, and refuses a line on another group\'s task', function () {
    [$pruning, $lathe] = ogTasks();
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $person = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01');
    $this->actingAs($treasurer)->post('/work-hours/paper', ['contact_id' => $person->id, 'received_date' => '2027-01-15', 'hours_on_sheet' => '3'])->assertSessionHasNoErrors();
    $sheet = PaperSheet::query()->sole();

    $this->actingAs($treasurer)->get('/work-hours/paper/'.$sheet->id)->assertOk()
        ->assertSee('Made-up pruning')->assertDontSee('Made-up lathe work');

    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $lathe->id, 'work_date' => '2027-01-10', 'hours' => '1'])
        ->assertSessionHasErrors('task_id');
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $pruning->id, 'work_date' => '2027-01-10', 'hours' => '1'])
        ->assertSessionHasNoErrors();
    expect(Entry::query()->sole()->task_id)->toBe($pruning->id);
});

it('lets a member start a project from Record time, without approval, and someone outside the group not (#460)', function () {
    [$pruning] = ogTasks();
    $empty = GroupsFixture::team('Made-up Bees', $pruning->project->group);
    $me = GroupsFixture::member($empty, ogResident(), '2020-01-01');

    $this->actingAs($me)->get('/work-hours/record')->assertOk()->assertSee('Your groups have no project yet')->assertDontSee('You are not a member of any group yet')
        ->assertSee('data-dialog-open="add-project"', false)->assertSee('value="'.$empty->id.'"', false);
    $this->post('/work-hours/projects', ['group_id' => $empty->id, 'name' => 'Made-up hives', 'back' => 'record', 'dialog' => 'add-project'])
        ->assertRedirect('/work-hours/record')->assertSessionHasNoErrors();
    $project = Project::query()->where('name', 'Made-up hives')->sole();
    $this->get('/work-hours/record')->assertSee('Made-up hives')->assertDontSee('Your groups have no project yet');

    // The hours go on a task of it at once, approved as it is added.
    $this->post('/work-hours/record', ['task_id' => 'new', 'project_id' => $project->id, 'new_task_name' => 'Made-up hive check', 'work_date' => '2027-01-15', 'hours' => '1'])->assertSessionHasNoErrors();
    expect(Task::query()->where('name', 'Made-up hive check')->sole()->approved_at)->not->toBeNull();

    $this->actingAs(ogResident())->post('/work-hours/projects', ['group_id' => $empty->id, 'name' => 'Made-up other'])->assertForbidden();
});

it('offers Join on Task lists by each group one is not in (#460)', function () {
    [$pruning, $lathe] = ogTasks();
    $me = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01');

    $this->actingAs($me)->get('/work-hours/tasks')->assertOk()
        ->assertSee('action="'.route('groups.join', $lathe->project->group_id, false).'"', false)
        ->assertDontSee('action="'.route('groups.join', $pruning->project->group_id, false).'"', false);
});
