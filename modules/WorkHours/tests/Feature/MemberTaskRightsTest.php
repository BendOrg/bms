<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Board\BoardJobs;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Project;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

// Work hours rights follow membership (#370): a group's current members manage its tasks.

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
});

function mrTeam(string $name = 'Greywater')
{
    $focus = Group::current()->where('name', 'Built Environment')->first() ?? GroupsFixture::focusGroup('Built Environment');

    return GroupsFixture::team($name, $focus);
}

it('lets a plain member manage their group\'s tasks and refuses a non-member', function () {
    $team = mrTeam();
    expect(Gate::forUser(GroupsFixture::member($team))->allows('manage-group-tasks', $team))->toBeTrue()
        ->and(Gate::forUser(GroupsFixture::resident())->allows('manage-group-tasks', $team))->toBeFalse();
});

it('gives a member nothing in the group\'s focus group or its teams, and nothing once they have left', function () {
    $focus = GroupsFixture::focusGroup('Built Environment');
    $team = GroupsFixture::team('Greywater', $focus);
    $member = GroupsFixture::member($team);
    $left = GroupsFixture::member($team, null, '2026-01-01', '2026-06-30');
    expect(Gate::forUser($member)->allows('manage-group-tasks', $focus))->toBeFalse()
        ->and(Gate::forUser($left)->allows('manage-group-tasks', $team))->toBeFalse();
});

it('refuses a project of the Coordination Committee and a board job posted to it', function () {
    $committee = GroupsFixture::committee();
    $admin = Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin)->post('/work-hours/projects', ['group_id' => $committee->id, 'name' => 'Committee project'])
        ->assertSessionHasErrors('group_id');
    expect(Project::query()->where('group_id', $committee->id)->exists())->toBeFalse();

    $member = GroupsFixture::member($committee);
    try {
        app(BoardJobs::class)->post($member, $committee, null, 'Tidy the hall', null, 1.0, null);
        $this->fail('The committee took a job.');
    } catch (ValidationException $e) {
        expect($e->errors()['where'][0])->toBe('Post the job to one of the committee\'s teams.');
    }
    expect(BoardJob::query()->count())->toBe(0);
});

it('offers the committee\'s teams, never the committee, when adding a project on the tasks page', function () {
    $committee = GroupsFixture::committee();
    $energy = GroupsFixture::team('Energy Resilience', $committee);

    $this->actingAs(Contact::factory()->systemAdmin()->create())->get('/work-hours/tasks')->assertOk()
        ->assertSee('>Coordination Committee › Energy Resilience</option>', false)
        ->assertDontSee('>Coordination Committee</option>', false);

    // A member of the committee alone may manage its tasks, but has nowhere to add a project.
    $this->actingAs(GroupsFixture::member($committee))->get('/work-hours/tasks')->assertOk()
        ->assertDontSee('Add the project');
    expect($energy->parent_id)->toBe($committee->id);
});

it('gives the auditor no task rights in a group they belong to', function () {
    $team = mrTeam();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    GroupsFixture::convenor($team, $auditor);

    expect(Gate::forUser($auditor)->allows('manage-wh-member-tasks'))->toBeFalse()
        ->and(Gate::forUser($auditor)->allows('manage-group-tasks', $team))->toBeFalse();
});
