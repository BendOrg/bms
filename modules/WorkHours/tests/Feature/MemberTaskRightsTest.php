<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Support\BendDate;
use Modules\Groups\Models\Group;
use Modules\Groups\Tree\GroupTree;
use Modules\WorkHours\Board\BoardJobs;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\AddTask;
use Modules\WorkHours\Tasks\ApprovesOnAdd;
use Modules\WorkHours\Tasks\TaskNotifier;
use Tests\Support\GroupsFixture;
use Tests\Support\PolicyFixture;
use Tests\Support\WorkHoursRulesFixture;

// Work hours rights follow membership (#370): a group's current members manage its tasks; the policy says
// whether a member's own task is approved as it is added.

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

it('approves a member\'s own task as it is added only while the setting says yes', function () {
    $team = mrTeam();
    $project = Project::factory()->create(['group_id' => $team->id]);
    $add = fn (Contact $by) => app(AddTask::class)->handle($by, $project, 'Clear the filter', null);
    $member = GroupsFixture::member($team);
    $convenor = GroupsFixture::convenor($team);
    PolicyFixture::change('work-contributions', ['wh.member_tasks_approved' => 'yes'], '2027-01-01');
    PolicyFixture::change('work-contributions', ['wh.member_tasks_approved' => 'no'], '2027-01-15');

    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00'));
    expect($add($member)->approved_by)->not->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    expect($add($member)->approved_by)->toBeNull()
        ->and($add($convenor)->approved_by)->not->toBeNull();
});

it('approves whatever someone who manages every group\'s tasks adds, and refuses a non-member\'s approval', function () {
    $team = mrTeam();
    $day = BendDate::today();
    $approves = app(ApprovesOnAdd::class);
    $finance = GroupsFixture::officer('finance-team');
    expect($approves->check($finance, $team, $day))->toBeTrue()
        ->and($approves->check(GroupsFixture::resident(), $team, $day))->toBeFalse();
});

it('stops with a clear message when the policy holds no value for the day', function () {
    $team = mrTeam();
    $member = GroupsFixture::member($team);
    $values = PolicyVersion::inForce(app(PolicyRegistry::class)->row('work-contributions'), '2027-01-01')->values();
    unset($values['wh.member_tasks_approved']);
    PolicyFixture::accept('work-contributions', $values, '2027-01-01');
    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00'));
    app(ApprovesOnAdd::class)->check($member, $team, BendDate::today());
})->throws(MissingPolicySetting::class, 'wh.member_tasks_approved');

it('emails the convenors, else the other members, else the holders of receive-task-review-emails', function () {
    $team = mrTeam();
    $adder = GroupsFixture::member($team);
    $other = GroupsFixture::member($team);
    $notifier = app(TaskNotifier::class);
    $reviewer = Contact::factory()->inGroup('admin-team')->create();

    expect($notifier->recipients($team, $adder)->modelKeys())->toBe([$other->id]);

    $convenor = GroupsFixture::convenor($team);
    expect($notifier->recipients($team, $adder)->modelKeys())->toBe([$convenor->id]);

    $empty = mrTeam('Fire systems');
    $solo = GroupsFixture::member($empty);
    expect($notifier->recipients($empty, $solo)->modelKeys())->toContain($reviewer->id)->not->toContain($solo->id);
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

it('lets a lone member\'s board job be checked by someone holding check-wh-lone-member-jobs, but not when others are members', function () {
    $team = mrTeam();
    $solo = GroupsFixture::member($team);
    $task = Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $team->id])->id]);
    $job = BoardJob::factory()->create(['task_id' => $task->id, 'state' => 'claimed', 'taken_by_contact_id' => $solo->id]);
    $checker = Contact::factory()->inGroup('bookkeepers')->create();
    $resident = Contact::factory()->inGroup('residents')->create();
    expect(Gate::forUser($checker)->allows('check-board-job', $job))->toBeTrue()
        ->and(Gate::forUser($resident)->allows('check-board-job', $job))->toBeFalse();

    GroupsFixture::member($team);
    expect(Gate::forUser($checker)->allows('check-board-job', $job->fresh()))->toBeFalse();
});

it('approves nobody lacking manage-wh-member-tasks on a group they belong to, whatever the setting says', function (string $setting) {
    $team = mrTeam();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    GroupsFixture::convenor($team, $auditor);
    PolicyFixture::change('work-contributions', ['wh.member_tasks_approved' => $setting], '2027-01-01');
    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00'));

    expect(Gate::forUser($auditor)->allows('manage-wh-member-tasks'))->toBeFalse()
        ->and(Gate::forUser($auditor)->allows('manage-group-tasks', $team))->toBeFalse()
        ->and(app(ApprovesOnAdd::class)->check($auditor, $team, BendDate::today()))->toBeFalse();
})->with(['member, setting yes' => ['yes'], 'convenor, setting no' => ['no']]);

it('refuses a lone member who has left, and a withdrawn group\'s lone member, the check of their board job', function () {
    $team = mrTeam();
    $solo = GroupsFixture::member($team, null, '2026-01-01', '2026-06-30');
    $task = Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $team->id])->id]);
    $job = BoardJob::factory()->create(['task_id' => $task->id, 'state' => 'claimed', 'taken_by_contact_id' => $solo->id]);
    $checker = Contact::factory()->inGroup('bookkeepers')->create();
    expect(Gate::forUser($checker)->allows('check-board-job', $job))->toBeFalse();

    $other = mrTeam('Fire systems');
    $lone = GroupsFixture::member($other);
    $task2 = Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $other->id, 'completed_at' => now()])->id]);
    $job2 = BoardJob::factory()->create(['task_id' => $task2->id, 'state' => 'claimed', 'taken_by_contact_id' => $lone->id]);
    expect(Gate::forUser($checker)->allows('check-board-job', $job2))->toBeTrue();
    app(GroupTree::class)->withdraw($other, 'Made-up: wound up', GroupsFixture::officer());
    expect(Gate::forUser($checker)->allows('check-board-job', $job2->fresh()))->toBeFalse();
});
