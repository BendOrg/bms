<?php

use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

// A job posted on the board is open work of its project, so the lists of a group's work show it (#445).

function bjlJob(Project $project, string $name, JobState $state = JobState::Open): BoardJob
{
    return BoardJob::factory()->create([
        'task_id' => Task::factory()->board()->create(['project_id' => $project->id, 'name' => $name])->id,
        'state' => $state, 'est_hours' => 1.5, 'needed_by' => '2027-01-31',
        'taken_by_contact_id' => $state === JobState::Open ? null : Contact::factory()->create()->id,
    ]);
}

beforeEach(function () {
    $this->group = Group::factory()->create(['name' => 'Building Team']);
    $this->project = Project::factory()->create(['group_id' => $this->group->id, 'name' => 'Bike shed']);
});

it('shows a posted job under its project, on Task lists and on the group page', function (string $page) {
    $job = bjlJob($this->project, 'Clean up the bikes');
    $url = $page === 'group' ? "/groups/{$this->group->id}" : '/work-hours/tasks';

    $this->actingAs(Contact::factory()->inGroup('residents')->create())->get($url)->assertOk()
        ->assertSeeInOrder(['Bike shed', 'Clean up the bikes', 'On the job board'])
        ->assertSee('31 Jan 2027')
        ->assertSee("href=\"/work-hours/board#job-{$job->id}\"", false)
        ->assertDontSee('No open tasks.');
})->with(['group', 'tasks']);

it('counts a posted job among the open tasks', function () {
    Task::factory()->create(['project_id' => $this->project->id]);
    bjlJob($this->project, 'Clean up the bikes');

    $this->actingAs(Contact::factory()->inGroup('residents')->create())->get('/work-hours/tasks')->assertSee('1 project, 2 open tasks');
});

it('marks a taken job, and leaves out one that is claimed, done or withdrawn', function () {
    bjlJob($this->project, 'Taken job', JobState::Taken);
    bjlJob($this->project, 'Claimed job', JobState::Claimed);
    bjlJob($this->project, 'Done job', JobState::Done);
    $gone = bjlJob($this->project, 'Withdrawn job', JobState::Withdrawn);
    $gone->withdrawn_at = now();
    $gone->withdrawal_reason = 'Not needed';
    $gone->save();

    $this->actingAs(Contact::factory()->inGroup('residents')->create())->get('/work-hours/tasks')->assertOk()
        ->assertSeeInOrder(['Taken job', 'Somebody has taken it'])
        ->assertDontSee('Claimed job')->assertDontSee('Done job')->assertDontSee('Withdrawn job');
});

it('offers the person who took a job to record hours on it, and nobody else (#476)', function () {
    $job = bjlJob($this->project, 'Clean up the bikes', JobState::Taken);
    $url = "/work-hours/record?task={$job->task_id}";

    $me = Contact::factory()->inGroup('residents')->create();
    $this->actingAs($me)->get('/work-hours/tasks')->assertSee('Somebody has taken it')->assertDontSee($url, false);
    $job->forceFill(['taken_by_contact_id' => $me->id])->save();
    $this->get('/work-hours/tasks')->assertSee('You have taken it')->assertSee($url, false);
});

it('gives a job no task buttons, even for the group\'s convenor', function () {
    $job = bjlJob($this->project, 'Clean up the bikes');

    $this->actingAs(GroupsFixture::convenor($this->group))->get('/work-hours/tasks')->assertOk()
        ->assertSee('Clean up the bikes')
        ->assertDontSee("/work-hours/tasks/{$job->task_id}/close")->assertDontSee("/work-hours/tasks/{$job->task_id}/decline");
});

it('offers no job in Record time to someone who did not take it', function () {
    WorkHoursRulesFixture::save();
    bjlJob($this->project, 'Clean up the bikes');
    Task::factory()->approved()->create(['project_id' => $this->project->id, 'name' => 'Paint the shed']);

    $this->actingAs(GroupsFixture::convenor($this->group))->get('/work-hours/record')->assertOk()
        ->assertSee('Paint the shed')->assertDontSee('Clean up the bikes');
});
