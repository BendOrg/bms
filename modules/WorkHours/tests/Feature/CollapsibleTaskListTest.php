<?php

use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;

it('shows each group as a closed section with its project and task counts', function () {
    $user = Contact::factory()->inGroup('residents')->create();
    $group = Group::factory()->create();
    $project = Project::factory()->create(['group_id' => $group->id]);
    Task::factory()->count(3)->create(['project_id' => $project->id]);

    $html = $this->actingAs($user)->get('/work-hours/tasks')->assertOk()->getContent();

    expect($html)->toContain('<details data-section');
    expect($html)->not->toContain('<details data-section open');
    expect($html)->toMatch('/<summary[^>]*>.*'.preg_quote(e($group->label()), '/').'.*1 project.*3 open tasks/s');
});

it('gives each group section and project card an id to come back to', function () {
    $project = Project::factory()->create();
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    $html = $this->get('/work-hours/tasks')->getContent();

    expect($html)->toContain('id="group-'.$project->group_id.'"')->toContain('id="project-'.$project->id.'"');
});

it('puts teams in folds inside their committee or focus group box, named without the group (#417)', function () {
    $cc = GroupsFixture::committee();
    $secretary = GroupsFixture::team('Secretarial Duties', $cc);
    $land = GroupsFixture::focusGroup('Land');
    $greywater = GroupsFixture::team('Greywater', $land);
    foreach ([[$secretary, 'Minutes'], [$land, 'Whole of Land'], [$greywater, 'Reed beds']] as [$group, $name]) {
        Task::factory()->count(2)->create(['project_id' => Project::factory()->create(['group_id' => $group->id, 'name' => $name])->id]);
    }

    $html = $this->actingAs(Contact::factory()->inGroup('residents')->create())->get('/work-hours/tasks')->assertOk()->getContent();

    // One box per head: its summary names the head and adds up its teams.
    expect(preg_match_all('/<details data-section/', $html))->toBe(2)
        ->and($html)->toMatch('/<summary[^>]*>.*?Coordination Committee.*?1 project, 2 open tasks.*?<\/summary>/s')
        ->and($html)->toMatch('/<summary[^>]*>.*?Land.*?2 projects, 4 open tasks.*?<\/summary>/s')
        // Inside, a fold per team (and one for the head's own projects), named on its own.
        ->and($html)->toMatch('/<details[^>]*id="group-'.$greywater->id.'"[^>]*>\s*<summary[^>]*>.*?Greywater.*?1 project, 2 open tasks/s')
        ->and($html)->toContain('On the group itself')
        ->and($html)->not->toContain('Land › Greywater')->not->toContain('Coordination Committee › Secretarial Duties');
});
