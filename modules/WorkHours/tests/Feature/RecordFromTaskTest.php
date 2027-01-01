<?php

use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

/* "Record hours" beside a task opens Record time with that task picked (#470). */

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->team = GroupsFixture::team('Made-up weeders', GroupsFixture::focusGroup('Made-up land'));
    $this->project = Project::factory()->create(['group_id' => $this->team->id, 'name' => 'Ivy']);
    $this->task = Task::factory()->create(['project_id' => $this->project->id, 'name' => 'Working bee']);
});

it('has the button on both lists for every resident, member or not, and the form starts with the task', function () {
    $this->actingAs(GroupsFixture::resident());
    foreach (['/work-hours/tasks', "/groups/{$this->team->id}"] as $page) {
        $this->get($page)->assertOk()->assertSee('href="/work-hours/record?task='.$this->task->id.'"', false)->assertSee('Record hours');
    }

    $html = $this->get("/work-hours/record?task={$this->task->id}")->assertOk()->getContent();
    expect($html)->toContain('data-picker-value="'.$this->task->id.'"')
        ->toMatch('/<option value="'.$this->task->id.'"[^>]*\sselected/');
    expect($this->get('/work-hours/record')->getContent())->toContain('data-picker-value=""');
});

it('offers it only where hours can be recorded', function () {
    $closed = Task::factory()->closed()->create(['project_id' => $this->project->id]);
    $this->actingAs(GroupsFixture::resident())->get('/work-hours/tasks')->assertDontSee("record?task={$closed->id}", false);
    foreach ([$closed->id, 999999, 'x'] as $not) {
        expect($this->get("/work-hours/record?task={$not}")->assertOk()->getContent())->toContain('data-picker-value=""');
    }

    // The auditor records nothing.
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/work-hours/tasks')->assertOk()->assertDontSee('record?task=', false);
});

it('keeps what was picked after a refused save, not the task in the address', function () {
    $other = Task::factory()->create(['project_id' => $this->project->id, 'name' => 'Mulching']);
    $this->actingAs(GroupsFixture::resident())->from("/work-hours/record?task={$this->task->id}")
        ->post('/work-hours/record', ['task_id' => $other->id, 'lines' => [['work_date' => '', 'hours' => '']]])->assertRedirect("/work-hours/record?task={$this->task->id}");

    expect($this->get("/work-hours/record?task={$this->task->id}")->getContent())->toContain('data-picker-value="'.$other->id.'"');
});
