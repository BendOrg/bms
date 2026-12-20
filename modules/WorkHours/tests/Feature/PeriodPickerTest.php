<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

it('opens the chosen period\'s page', function () {
    $user = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=summary')
        ->assertRedirect('/work-hours/periods/2026-07-01/summary');
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=overview')
        ->assertRedirect('/work-hours/periods/2026-07-01');
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=tasks')
        ->assertRedirect('/work-hours/periods/2026-07-01/tasks');
});

it('refuses a page or period it does not know', function () {
    $user = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=lots')->assertNotFound();
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=https://evil.example')->assertNotFound();
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-02&to=summary')->assertNotFound();
    $this->actingAs($user)->get('/work-hours/periods/go?to=summary')->assertNotFound();
});

it('is the summary\'s picker', function () {
    $user = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($user)->get('/work-hours/periods/2027-01-01/summary')->assertOk()
        ->assertSee('action="/work-hours/periods/go"', false)
        ->assertSee('name="to" value="summary"', false)
        ->assertSee('<option value="2027-01-01" selected>', false);
});

it('opens one task\'s entries in the chosen period, and refuses a task that is no number', function () {
    $user = Contact::factory()->inGroup('finance-team')->create();

    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=task&task=42')
        ->assertRedirect('/work-hours/periods/2026-07-01/tasks/42');
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=task')->assertNotFound();
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=task&task=x')->assertNotFound();
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to=task&task[]=1')->assertNotFound();
});

it('heads a task\'s entries page with the task\'s full path and gives it the picker', function () {
    $user = Contact::factory()->inGroup('finance-team')->create();
    $group = Group::factory()->create(['name' => 'Gardens']);
    $project = Project::factory()->create(['group_id' => $group->id, 'name' => 'Trees']);
    $task = Task::factory()->create(['name' => 'Prune', 'project_id' => $project->id]);

    $this->actingAs($user)->get('/work-hours/periods/2027-01-01/tasks/'.$task->id)->assertOk()
        ->assertSeeInOrder(['<h1', 'Gardens › Trees › Prune', 'Jan 2027', '</h1>'], false)
        ->assertSee('name="to" value="task"', false)
        ->assertSee('name="task" value="'.$task->id.'"', false)
        ->assertSee('<option value="2027-01-01" selected>', false);
});

it('gives every period page the picker, and opens each of them (#417)', function (string $to, string $path) {
    $user = Contact::factory()->inGroup('finance-team')->create();

    $this->actingAs($user)->get('/work-hours/periods/2027-01-01'.$path)->assertOk()
        ->assertSee('name="to" value="'.$to.'"', false)
        ->assertSee('<option value="2027-01-01" selected>', false);
    $this->actingAs($user)->get('/work-hours/periods/go?period=2026-07-01&to='.$to)
        ->assertRedirect('/work-hours/periods/2026-07-01'.$path);
})->with([
    'unapproved' => ['unapproved', '/unapproved'],
    'shortfall' => ['shortfall', '/shortfall'],
    'doubles' => ['doubles', '/doubles'],
]);
