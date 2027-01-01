<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\RecordForm;
use Tests\Support\WorkHoursRulesFixture;

// Hours go on any group's tasks, and whoever works for a group becomes a member from the day of the work (#460, #462).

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

/** @return list<string> the person's memberships of the task's group, as from/until */
function ogSpans(Contact $person, Task $task): array
{
    return GroupMembership::query()->whereNull('withdrawn_at')->where('contact_id', $person->id)->where('group_id', $task->project->group_id)
        ->orderBy('from_date')->get()->map(fn (GroupMembership $m) => $m->from_date->toDateString().'/'.$m->until_date?->toDateString())->all();
}

function ogResident(): Contact
{
    $person = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    // A resident lives at Bend, so they can be picked as the worker on a day (#417).
    Occupancy::factory()->create(['contact_id' => $person->id]);

    return $person;
}

it('lists every group\'s tasks on Record time, also to a resident in no group', function () {
    ogTasks();

    $this->actingAs(ogResident())->get('/work-hours/record')->assertOk()
        ->assertSee('Made-up pruning')->assertSee('Made-up trees')->assertSee('Made-up lathe work')->assertSee('Made-up tools')
        ->assertSee('that makes you a member from that day')->assertDontSee('You are not a member of any group yet');
});

it('takes hours on a task of a group the worker is not in, and makes them a member from that day', function () {
    [$pruning, $lathe] = ogTasks();
    $me = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01');

    $this->actingAs($me)->post('/work-hours/record', RecordForm::line(['task_id' => $lathe->id, 'work_date' => '2027-01-15', 'hours' => '2']))->assertSessionHasNoErrors()
        ->assertSessionHas('status', "Recorded 2 hours on 15 January 2027. You're now a member of Made-up Workshop too.");
    expect(Entry::query()->sole()->task_id)->toBe($lathe->id)->and(ogSpans($me, $lathe))->toBe(['2027-01-15/']);

    // In the group already: nothing changes, and nothing is said about it. An earlier day moves the start.
    $this->post('/work-hours/record', RecordForm::line(['task_id' => $lathe->id, 'work_date' => '2027-01-16', 'hours' => '1']))->assertSessionHas('status', 'Recorded 1 hours on 16 January 2027.');
    $this->post('/work-hours/record', RecordForm::line(['task_id' => $lathe->id, 'work_date' => '2027-01-10', 'hours' => '1']))->assertSessionHasNoErrors();
    expect(ogSpans($me, $lathe))->toBe(['2027-01-10/']);
});

it('adds no member when the entry is refused, or when the hours are on a job from the board', function () {
    [, $lathe] = ogTasks();
    $me = ogResident();
    $this->actingAs($me)->post('/work-hours/record', RecordForm::line(['task_id' => $lathe->id, 'work_date' => '2027-01-15', 'hours' => '40']))->assertSessionHasErrors('lines.0.hours');
    expect(ogSpans($me, $lathe))->toBe([]);

    $job = BoardJob::factory()->create(['task_id' => Task::factory()->board()->create(['project_id' => $lathe->project_id])->id, 'state' => JobState::Taken, 'taken_by_contact_id' => $me->id]);
    $this->post('/work-hours/record', RecordForm::line(['task_id' => $job->task_id, 'work_date' => '2027-01-18', 'hours' => '1']))->assertSessionHasNoErrors();
    expect(ogSpans($me, $lathe))->toBe([]);
});

it('makes someone who left a member again for the later day they worked', function () {
    [$pruning] = ogTasks();
    $left = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01', '2027-01-05');

    $this->actingAs($left)->post('/work-hours/record', RecordForm::line(['task_id' => $pruning->id, 'work_date' => '2027-01-05', 'hours' => '1']))->assertSessionHasNoErrors();
    expect(ogSpans($left, $pruning))->toBe(['2020-01-01/2027-01-05']);
    $this->post('/work-hours/record', RecordForm::line(['task_id' => $pruning->id, 'work_date' => '2027-01-08', 'hours' => '1']))->assertSessionHasNoErrors();
    expect(ogSpans($left, $pruning))->toBe(['2020-01-01/2027-01-05', '2027-01-08/']);
});

it('takes a new task in another group\'s project too, and joins that group', function () {
    [, $lathe] = ogTasks();
    $me = ogResident();

    $this->actingAs($me)->post('/work-hours/record', RecordForm::line(['task_id' => 'new', 'project_id' => $lathe->project_id, 'new_task_name' => 'Made-up sharpening', 'work_date' => '2027-01-15', 'hours' => '1']))
        ->assertSessionHasNoErrors();
    expect(Task::query()->where('name', 'Made-up sharpening')->exists())->toBeTrue()->and(ogSpans($me, $lathe))->toBe(['2027-01-15/']);
});

it('makes the worker, not the officer who records for them, a member', function () {
    [, $lathe] = ogTasks();
    $staff = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);
    $worker = ogResident();

    $this->actingAs($staff)->post('/work-hours/record', RecordForm::line(['task_id' => $lathe->id, 'worker_contact_id' => $worker->id, 'work_date' => '2027-01-15', 'hours' => '2']))
        ->assertSessionHasNoErrors()->assertSessionHas('status', "Recorded 2 hours on 15 January 2027. {$worker->name} is now a member of Made-up Workshop too.");
    expect(Entry::query()->sole()->worker_contact_id)->toBe($worker->id)
        ->and(ogSpans($worker, $lathe))->toBe(['2027-01-15/'])->and(ogSpans($staff, $lathe))->toBe([]);
});

it('makes someone who has left Bend a member for the day they worked only', function () {
    [$pruning] = ogTasks();
    $gone = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $gone->id, 'moved_in' => '2020-01-01', 'moved_out' => '2027-01-17']);

    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->post('/work-hours/record', RecordForm::line(['task_id' => $pruning->id, 'worker_contact_id' => $gone->id, 'work_date' => '2027-01-15', 'hours' => '2']))
        ->assertSessionHasNoErrors();
    expect(ogSpans($gone, $pruning))->toBe(['2027-01-15/2027-01-15']);
});

it('lists every group\'s tasks on a paper sheet, and a line makes the sheet\'s person a member', function () {
    [$pruning, $lathe] = ogTasks();
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $person = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01');
    $this->actingAs($treasurer)->post('/work-hours/paper', ['contact_id' => $person->id, 'received_date' => '2027-01-15', 'hours_on_sheet' => '3'])->assertSessionHasNoErrors();
    $sheet = PaperSheet::query()->sole();

    $this->get('/work-hours/paper/'.$sheet->id)->assertOk()->assertSee('Made-up pruning')->assertSee('Made-up lathe work');
    $this->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $lathe->id, 'work_date' => '2027-01-10', 'hours' => '1'])->assertSessionHasNoErrors();
    expect(Entry::query()->sole()->task_id)->toBe($lathe->id)->and(ogSpans($person, $lathe))->toBe(['2027-01-10/']);
});

it('lets a member start a project from Record time, without approval, and someone outside the group not (#460)', function () {
    [$pruning] = ogTasks();
    $empty = GroupsFixture::team('Made-up Bees', $pruning->project->group);
    $me = GroupsFixture::member($empty, ogResident(), '2020-01-01');

    $this->actingAs($me)->get('/work-hours/record')->assertOk()
        ->assertSee('data-dialog-open="add-project"', false)->assertSee('value="'.$empty->id.'"', false);
    $this->post('/work-hours/projects', ['group_id' => $empty->id, 'name' => 'Made-up hives', 'back' => 'record', 'dialog' => 'add-project'])
        ->assertRedirect('/work-hours/record')->assertSessionHasNoErrors();
    $project = Project::query()->where('name', 'Made-up hives')->sole();
    $this->get('/work-hours/record')->assertSee('Made-up hives');

    // The hours go on a task of it at once.
    $this->post('/work-hours/record', RecordForm::line(['task_id' => 'new', 'project_id' => $project->id, 'new_task_name' => 'Made-up hive check', 'work_date' => '2027-01-15', 'hours' => '1']))->assertSessionHasNoErrors();
    expect(Task::query()->where('name', 'Made-up hive check')->exists())->toBeTrue();

    $this->actingAs(ogResident())->post('/work-hours/projects', ['group_id' => $empty->id, 'name' => 'Made-up other'])->assertForbidden();
});

it('offers Join on Task lists by each group one is not in (#460)', function () {
    [$pruning, $lathe] = ogTasks();
    $me = GroupsFixture::member($pruning->project->group, ogResident(), '2020-01-01');

    $this->actingAs($me)->get('/work-hours/tasks')->assertOk()
        ->assertSee('action="'.route('groups.join', $lathe->project->group_id, false).'"', false)
        ->assertDontSee('action="'.route('groups.join', $pruning->project->group_id, false).'"', false);
});
