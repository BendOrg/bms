<?php

use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\AuditEntry;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

// A group's projects on the group's own page (#417, docs/superpowers/specs/2026-12-21-group-projects-design.md).

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
});

/** @return array{Group, Project, Task} a team under a focus group, with an open project and one open task */
function gpScene(): array
{
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Built Environment'));
    $project = Project::factory()->create(['group_id' => $team->id, 'name' => 'Reed beds']);
    $task = Task::factory()->create(['project_id' => $project->id, 'name' => 'Clear the inlet']);

    return [$team, $project, $task];
}

it('lists a team\'s open projects and their tasks on its page, with the buttons for whoever manages its tasks', function () {
    [$team, $project] = gpScene();
    Project::factory()->create(['group_id' => $team->id, 'name' => 'Old pond', 'completed_at' => now()]);

    $this->actingAs(GroupsFixture::convenor($team))->get("/groups/{$team->id}")->assertOk()
        ->assertSeeInOrder(['Projects', 'Add a project', 'Reed beds', 'Add a task', 'Rename', 'Complete the project', 'Clear the inlet'])
        ->assertDontSee('Old pond')
        ->assertSee('id="project-'.$project->id.'"', false);
});

it('shows the projects without the buttons to someone who may not manage the group\'s tasks', function () {
    [$team] = gpScene();

    $this->actingAs(GroupsFixture::resident())->get("/groups/{$team->id}")->assertOk()
        ->assertSee('Reed beds')->assertSee('Clear the inlet')
        ->assertDontSee('Add a project')->assertDontSee('>Rename<', false)->assertDontSee('Complete the project');
});

it('gives the committee\'s page no Projects section, since the committee holds none', function () {
    $cc = GroupsFixture::committee();

    $this->actingAs(GroupsFixture::officer('finance-team'))->get("/groups/{$cc->id}")->assertOk()
        ->assertDontSee('Add a project');
});

it('renames a project by an audited save, and returns to the group page', function () {
    [$team, $project] = gpScene();
    $this->actingAs(GroupsFixture::member($team));

    $this->post("/work-hours/projects/{$project->id}/rename", ['name' => '  Reed beds (north)  ', 'back' => 'group', 'dialog' => 'rename-project-'.$project->id])
        ->assertRedirect("/groups/{$team->id}#project-{$project->id}");

    expect($project->fresh()->name)->toBe('Reed beds (north)')
        ->and(AuditEntry::query()->where('subject_type', Project::class)->where('subject_id', $project->id)->where('action', 'update')->count())->toBe(1);
});

it('refuses a blank or long name, a completed project, and someone who may not manage the group\'s tasks', function () {
    [$team, $project] = gpScene();
    $member = GroupsFixture::member($team);

    $this->actingAs($member)->post("/work-hours/projects/{$project->id}/rename", ['name' => ' '])->assertSessionHasErrors('name');
    $this->actingAs($member)->post("/work-hours/projects/{$project->id}/rename", ['name' => str_repeat('x', 121)])->assertSessionHasErrors('name');
    $done = Project::factory()->create(['group_id' => $team->id, 'name' => 'Done', 'completed_at' => now()]);
    $this->actingAs($member)->post("/work-hours/projects/{$done->id}/rename", ['name' => 'Again'])->assertSessionHasErrors('project');
    $this->actingAs(GroupsFixture::resident())->post("/work-hours/projects/{$project->id}/rename", ['name' => 'Taken'])->assertForbidden();

    expect($project->fresh()->name)->toBe('Reed beds')->and($done->fresh()->name)->toBe('Done');
});

it('returns to the group page after adding a project, a task or completing one from there, and to Task lists otherwise', function () {
    [$team, $project] = gpScene();
    $this->actingAs(GroupsFixture::member($team));

    $this->post('/work-hours/projects', ['group_id' => $team->id, 'name' => 'Swales', 'back' => 'group'])
        ->assertRedirect("/groups/{$team->id}#project-".Project::query()->where('name', 'Swales')->sole()->id);
    $this->post("/work-hours/projects/{$project->id}/tasks", ['name' => 'Rake', 'back' => 'group'])
        ->assertRedirect("/groups/{$team->id}#project-{$project->id}");
    $this->actingAs(GroupsFixture::convenor($team))->post("/work-hours/projects/{$project->id}/complete", ['back' => 'group'])
        ->assertRedirect("/groups/{$team->id}#projects");
    // Anything else in `back` is ignored: the way back is never a free address.
    $this->post('/work-hours/projects', ['group_id' => $team->id, 'name' => 'Ponds', 'back' => 'https://example.com'])
        ->assertRedirect('/work-hours/tasks#project-'.Project::query()->where('name', 'Ponds')->sole()->id);
});
