<?php

use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

/* A task or project closed by mistake comes back (#452). */

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->group = Group::factory()->create(['name' => 'Made-up gardeners']);
    $this->project = Project::factory()->create(['group_id' => $this->group->id, 'name' => 'Reed beds']);
    $this->convenor = GroupsFixture::convenor($this->group);
});

it('asks before closing a task or completing a project, and says that it can be undone', function () {
    Task::factory()->create(['project_id' => $this->project->id, 'name' => 'Weeding']);

    $this->actingAs($this->convenor)->get('/work-hours/tasks')->assertOk()
        ->assertSee('Close “Weeding”?')->assertSee('Close the task')->assertSee('you can reopen it')->assertSee('Closed tasks and projects');
    $this->get("/groups/{$this->group->id}")->assertOk()
        ->assertSee('Complete “Reed beds”?')->assertSee('together with its 1 open task')
        ->assertSee("/work-hours/tasks/closed?group={$this->group->id}", false);
});

it('takes a task back in the row it was closed in', function () {
    $task = Task::factory()->create(['project_id' => $this->project->id]);

    $this->actingAs($this->convenor)->withHeader('HX-Request', 'true')->post("/work-hours/tasks/{$task->id}/close")
        ->assertOk()->assertSee('Closed')->assertSee("/work-hours/tasks/{$task->id}/reopen", false);
    $this->post("/work-hours/tasks/{$task->id}/reopen")
        ->assertOk()->assertSee('Open')->assertSee("/work-hours/tasks/{$task->id}/close", false);

    expect($task->fresh()->status)->toBe(TaskStatus::Listed);
});

it('lists closed tasks, reopens one, and keeps its hours counting all along', function () {
    $task = Task::factory()->closed()->create(['project_id' => $this->project->id, 'name' => 'Weeding']);
    $entry = Entry::factory()->create(['task_id' => $task->id]);
    Task::factory()->create(['project_id' => $this->project->id, 'name' => 'Still open']);

    $this->actingAs($this->convenor)->get('/work-hours/tasks/closed')->assertOk()->assertSee('Weeding')->assertDontSee('Still open');
    $this->post("/work-hours/tasks/{$task->id}/reopen", ['back' => 'closed', 'group' => $this->group->id, 'q' => 'weed'])
        ->assertRedirect("/work-hours/tasks/closed?group={$this->group->id}&q=weed")
        ->assertSessionHas('status', 'The task "Weeding" is open again, in Made-up gardeners › Reed beds.');

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Listed)->and($task->closed_by)->toBeNull()->and($task->closed_at)->toBeNull()
        ->and($task->counts())->toBeTrue()->and($entry->fresh()->withdrawn_at)->toBeNull()
        ->and(Task::query()->open()->whereKey($task->id)->exists())->toBeTrue()
        ->and(AuditEntry::query()->orderByDesc('seq')->value('summary'))->toContain((string) $task->id);
    $this->get('/work-hours/tasks')->assertSee('Weeding');
});

it('reopens a completed project with the tasks that were open, before any of its closed tasks', function () {
    $open = Task::factory()->create(['project_id' => $this->project->id, 'name' => 'Weeding']);
    $closed = Task::factory()->closed()->create(['project_id' => $this->project->id, 'name' => 'Digging']);
    $this->actingAs($this->convenor)->post("/work-hours/projects/{$this->project->id}/complete")->assertSessionHasNoErrors();

    $this->get('/work-hours/tasks/closed')->assertOk()->assertSee('Reed beds')->assertSee('Reopen its project first');
    $this->post("/work-hours/tasks/{$closed->id}/reopen", ['back' => 'closed'])
        ->assertSessionHasErrors(['task' => 'The task\'s project is completed. Reopen the project first.']);

    $this->post("/work-hours/projects/{$this->project->id}/reopen")->assertRedirect('/work-hours/tasks/closed')->assertSessionHasNoErrors();
    expect($this->project->fresh()->completed_at)->toBeNull()->and($this->project->fresh()->completed_by)->toBeNull()
        ->and(Task::query()->open()->whereKey($open->id)->exists())->toBeTrue()
        ->and($closed->fresh()->status)->toBe(TaskStatus::Closed);
});

it('reopens nothing that is not closed, and nothing under a withdrawn group', function () {
    $task = Task::factory()->create(['project_id' => $this->project->id]);
    $declined = Task::factory()->declined()->create(['project_id' => $this->project->id]);
    $officer = Contact::factory()->inGroup('finance-team')->create();

    $this->actingAs($officer);
    foreach ([$task, $declined] as $not) {
        $this->post("/work-hours/tasks/{$not->id}/reopen", ['back' => 'closed'])->assertSessionHasErrors(['task' => 'Only a closed task can be reopened.']);
    }
    $this->post("/work-hours/projects/{$this->project->id}/reopen")->assertSessionHasErrors(['project' => 'Only a completed project can be reopened.']);

    $gone = Group::factory()->create();
    $done = Project::factory()->create(['group_id' => $gone->id, 'completed_at' => now()]);
    $shut = Task::factory()->closed()->create(['project_id' => Project::factory()->create(['group_id' => $gone->id])->id]);
    $gone->withdraw('Made-up reason', $officer);
    $this->post("/work-hours/projects/{$done->id}/reopen")->assertSessionHasErrors('project');
    $this->post("/work-hours/tasks/{$shut->id}/reopen", ['back' => 'closed'])->assertSessionHasErrors('task');
});

it('shows the page and the button only to those who may close a group\'s tasks, and only their groups', function () {
    $task = Task::factory()->closed()->create(['project_id' => $this->project->id, 'name' => 'Weeding']);
    $other = Task::factory()->closed()->create(['name' => 'Another group\'s work']);

    $this->actingAs(GroupsFixture::resident())->get('/work-hours/tasks/closed')->assertForbidden();
    $this->get('/work-hours/tasks')->assertOk()->assertDontSee('Closed tasks and projects');
    $this->post("/work-hours/tasks/{$task->id}/reopen")->assertForbidden();
    $this->post("/work-hours/projects/{$this->project->id}/reopen")->assertForbidden();

    $this->actingAs($this->convenor)->get('/work-hours/tasks/closed')->assertOk()->assertSee('Weeding')->assertDontSee('Another group');
    // A group that is not theirs is no way in: the filter falls back to their own.
    $this->get("/work-hours/tasks/closed?group={$other->project->group_id}")->assertOk()->assertDontSee('Another group');
});

it('finds closed work by its words, taken as they are', function () {
    Task::factory()->closed()->create(['project_id' => $this->project->id, 'name' => '100% compost']);
    Task::factory()->closed()->create(['project_id' => $this->project->id, 'name' => 'Digging']);

    $this->actingAs($this->convenor)->get('/work-hours/tasks/closed?q='.urlencode('0%'))->assertOk()->assertSee('100% compost')->assertDontSee('Digging');
    $this->get('/work-hours/tasks/closed?q=reed')->assertSee('Digging');
});

it('leaves closing and reopening to the convenor, the focus group\'s convenor and the officers, not to every member (#471)', function () {
    $focus = GroupsFixture::focusGroup('Made-up land');
    $team = GroupsFixture::team('Made-up weeders', $focus);
    $project = Project::factory()->create(['group_id' => $team->id, 'name' => 'Ivy']);
    $member = GroupsFixture::member($team);
    $beside = GroupsFixture::convenor(GroupsFixture::team('Made-up planters', $focus));

    foreach ([$member, $beside, GroupsFixture::member($focus)] as $not) {
        $task = Task::factory()->create(['project_id' => $project->id]);
        $shut = Task::factory()->closed()->create(['project_id' => $project->id]);
        $this->actingAs($not)->get('/work-hours/tasks')->assertOk()->assertDontSee("/work-hours/tasks/{$task->id}/close", false);
        $this->get("/groups/{$team->id}")->assertOk()->assertDontSee('Complete the project')->assertDontSee("/work-hours/tasks/closed?group={$team->id}", false);
        $this->post("/work-hours/tasks/{$task->id}/close")->assertForbidden();
        $this->post("/work-hours/tasks/{$shut->id}/reopen")->assertForbidden();
        $this->post("/work-hours/projects/{$project->id}/complete")->assertForbidden();
        expect($task->fresh()->status)->toBe(TaskStatus::Listed)->and($project->fresh()->completed_at)->toBeNull();
    }
    // A member still starts and renames projects.
    $this->actingAs($member)->get("/groups/{$team->id}")->assertSee('Add a project')->assertSee('Rename the project');

    foreach ([GroupsFixture::convenor($team), GroupsFixture::convenor($focus), Contact::factory()->inGroup('admin-team')->create()] as $may) {
        $task = Task::factory()->create(['project_id' => $project->id]);
        $this->actingAs($may)->get('/work-hours/tasks')->assertOk()->assertSee("/work-hours/tasks/{$task->id}/close", false)->assertSee('Closed tasks and projects');
        $this->get("/groups/{$team->id}")->assertOk()->assertSee('Complete the project');
        $this->post("/work-hours/tasks/{$task->id}/close")->assertSessionHasNoErrors();
        expect($task->fresh()->status)->toBe(TaskStatus::Closed);
        $this->post("/work-hours/tasks/{$task->id}/reopen")->assertSessionHasNoErrors();
        $this->post("/work-hours/projects/{$project->id}/complete")->assertSessionHasNoErrors();
        $this->post("/work-hours/projects/{$project->id}/reopen")->assertSessionHasNoErrors();
        expect($project->fresh()->completed_at)->toBeNull();
    }
});
