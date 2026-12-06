<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\Person;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;

uses(RefreshDatabase::class);

it('shows each group as a closed section with its project and task counts', function () {
    $user = Contact::factory()->level(AccessLevel::Neighbour)->create();
    Person::factory()->create(['user_id' => $user->id, 'email' => $user->email, 'details_confirmed_at' => now()]);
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
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create());

    $html = $this->get('/work-hours/tasks')->getContent();

    expect($html)->toContain('id="group-'.$project->group_id.'"')->toContain('id="project-'.$project->id.'"');
});
