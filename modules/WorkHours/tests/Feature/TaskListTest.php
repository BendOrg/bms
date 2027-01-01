<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupRole;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
});

/** @return array{0: Contact, 1: Contact} */
function tlResident(string $level = 'residents'): array
{
    $user = Contact::factory()->inGroup($level)->create();
    $person = $user;

    return [$user, $person];
}

function tlConvenor(Group $group, string $level = 'residents'): Contact
{
    [$user, $person] = tlResident($level);
    GroupsFixture::convenor($group, $person);

    return $user;
}

function tlUnapproved(Project $project, Contact $addedBy, array $attributes = []): Task
{
    return Task::factory()->create([
        'project_id' => $project->id,
        'added_by' => $addedBy->id,
        'approved_by' => null,
        'approved_at' => null,
    ] + $attributes);
}

it('gives each work-hours ability to exactly the starter groups the map names, and every one to a system admin', function () {
    $matrix = [
        'record-for-others' => ['finance-team', 'bookkeepers', 'admin-team'],
        'view-wh-periods' => ['finance-team', 'bookkeepers', 'admin-team', 'auditors'],
        'view-wh-households' => ['finance-team', 'admin-team'],
        'move-wh-entries' => ['finance-team', 'admin-team'],
        'view-wh-reports' => ['finance-team', 'bookkeepers', 'admin-team', 'auditors'],
        'manage-exemptions' => ['finance-team', 'admin-team'],
        'view-exemptions' => ['finance-team', 'admin-team', 'auditors'],
        'manage-paper-sheets' => ['finance-team', 'bookkeepers', 'admin-team'],
        'withdraw-any-entry' => ['finance-team', 'admin-team'],
        'keep-doubles' => ['finance-team', 'bookkeepers', 'admin-team'],
        'review-tasks' => ['finance-team', 'admin-team'],
    ];

    $people = [
        ...array_map(fn (string $group) => [$group, Contact::factory()->inGroup($group)->create()],
            ['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors']),
        ['system-admin', Contact::factory()->systemAdmin()->create()],
        ['leaving-user', Contact::factory()->leavingUser()->create()],
        ['none', Contact::factory()->withoutLogin()->create(['email' => 'none@example.test'])],
    ];
    foreach ($people as [$who, $user]) {
        foreach ($matrix as $gate => $allowed) {
            expect(Gate::forUser($user)->allows($gate))->toBe($who === 'system-admin' || in_array($who, $allowed, true), "$gate for {$who}");
        }
    }
});

it('lets the group\'s current members (convenors too), the Treasurer and the Secretary manage its tasks', function () {
    $group = Group::factory()->create();
    $other = Group::factory()->create();
    $convenor = tlConvenor($group);
    [$member, $memberPerson] = tlResident();
    GroupsFixture::member($group, $memberPerson);
    [$former, $formerPerson] = tlResident();
    // Convened until yesterday; the convenor role has ended, but they are still a member.
    GroupsFixture::convenor($group, $formerPerson, now()->subMonth()->toDateString());
    $ended = GroupRole::query()->where('contact_id', $formerPerson->id)->sole();
    $ended->endOn(now()->subDay()->toDateString(), null);
    $levelConvenor = Contact::factory()->inGroup('convenors')->create();
    $auditorConvenor = tlConvenor($group, 'auditors');

    expect(Gate::forUser($convenor)->allows('manage-group-tasks', $group))->toBeTrue()
        ->and(Gate::forUser($convenor)->allows('manage-group-tasks', $other))->toBeFalse()
        ->and(Gate::forUser($member)->allows('manage-group-tasks', $group))->toBeTrue()
        ->and(Gate::forUser($member)->allows('manage-group-tasks', $other))->toBeFalse()
        ->and(Gate::forUser($former)->allows('manage-group-tasks', $group))->toBeTrue()
        ->and(Gate::forUser($levelConvenor)->allows('manage-group-tasks', $group))->toBeFalse()
        ->and(Gate::forUser($auditorConvenor)->allows('manage-group-tasks', $group))->toBeFalse()
        ->and(Gate::forUser(Contact::factory()->inGroup('finance-team')->create())->allows('manage-group-tasks', $other))->toBeTrue()
        ->and(Gate::forUser(Contact::factory()->inGroup('admin-team')->create())->allows('manage-group-tasks', $other))->toBeTrue()
        ->and(Gate::forUser(Contact::factory()->inGroup('bookkeepers')->create())->allows('manage-group-tasks', $other))->toBeFalse();
});

it('gives Task lists its own Work hours menu item, for those who take part only (#417)', function () {
    [$neighbour] = tlResident();
    $this->actingAs($neighbour)->get('/work-hours/tasks')->assertOk()->assertSee('Work hours');
    expect($this->get('/work-hours/tasks')->getContent())->toMatch('/<a href="\/work-hours\/tasks"[^>]*data-current="true"/');

    expect(Str::between($this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/')->assertOk()->getContent(), 'aria-label="Pages">', '</nav>'))
        ->not->toContain('href="/work-hours/tasks"')->not->toContain('href="/work-hours/board"');
});

it('lists a neighbour\'s new task at once, not yet approved', function () {
    $project = Project::factory()->create(['name' => 'Made-up windbreak']);
    [$neighbour] = tlResident();

    $this->actingAs($neighbour)->post("/work-hours/projects/{$project->id}/tasks", ['name' => 'Weed the made-up strip', 'scope' => 'Not the planted windbreak strip'])
        ->assertRedirect("/work-hours/tasks#project-{$project->id}");

    $task = Task::query()->where('name', 'Weed the made-up strip')->sole();
    expect($task->status)->toBe(TaskStatus::Listed)
        ->and($task->approved_at)->toBeNull()
        ->and($task->approved_by)->toBeNull()
        ->and($task->added_by)->toBe($neighbour->id)
        ->and($task->scope)->toBe('Not the planted windbreak strip');

    $this->get('/work-hours/tasks')->assertOk()->assertSee('Made-up windbreak')->assertSee('Weed the made-up strip');
});

it('refuses a task without a name', function () {
    $project = Project::factory()->create();
    [$neighbour] = tlResident();

    $this->actingAs($neighbour)->post("/work-hours/projects/{$project->id}/tasks", ['name' => ' '])->assertSessionHasErrors('name');

    expect(Task::query()->count())->toBe(0);
});

it('refuses a task under a completed project', function () {
    $project = Project::factory()->create(['completed_at' => now()]);
    [$neighbour] = tlResident();

    $this->actingAs($neighbour)->post("/work-hours/projects/{$project->id}/tasks", ['name' => 'Made-up task'])->assertSessionHasErrors('name');

    expect(Task::query()->count())->toBe(0);
});

it('approves a task a convenor of the group adds', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);

    $this->actingAs($convenor)->post("/work-hours/projects/{$project->id}/tasks", ['name' => 'Made-up convenor task'])->assertRedirect("/work-hours/tasks#project-{$project->id}");

    $task = Task::query()->where('name', 'Made-up convenor task')->sole();
    expect($task->approved_by)->toBe($convenor->id)
        ->and($task->approved_at)->not->toBeNull();
});

it('lets a convenor approve another\'s task, with an audit entry', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    [$neighbour] = tlResident();
    $task = tlUnapproved($project, $neighbour, ['name' => 'Made-up approvable task']);

    $this->actingAs($convenor)->get('/work-hours/tasks')->assertSee('Not yet approved')->assertSee('Made-up approvable task');

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/approve", [], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('Made-up approvable task')->assertSee('id="task-'.$task->id.'"', false);

    $task->refresh();
    expect($task->approved_by)->toBe($convenor->id)
        ->and($task->approved_at)->not->toBeNull()
        ->and(AuditEntry::query()->where('subject_type', Task::class)->where('subject_id', $task->id)->where('action', 'update')->exists())->toBeTrue();
});

it('does not let anyone approve or decline a task they added', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    $task = tlUnapproved($project, $convenor);
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $own = tlUnapproved($project, $treasurer);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/approve")->assertForbidden();
    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up note'])->assertForbidden();
    $this->actingAs($treasurer)->post("/work-hours/tasks/{$own->id}/approve")->assertForbidden();

    expect($task->fresh()->approved_at)->toBeNull()
        ->and($task->fresh()->status)->toBe(TaskStatus::Listed)
        ->and($own->fresh()->approved_at)->toBeNull();
});

it('needs a note to decline, and then marks the task declined', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    [$neighbour] = tlResident();
    $task = tlUnapproved($project, $neighbour);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => ' '])->assertSessionHasErrors('note');
    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => ''], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('Give a note');
    expect($task->fresh()->status)->toBe(TaskStatus::Listed);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'], ['HX-Request' => 'true'])->assertOk();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Declined)
        ->and($task->declined_by)->toBe($convenor->id)
        ->and($task->declined_at)->not->toBeNull()
        ->and($task->note)->toBe('Made-up: not group work')
        ->and($task->counts())->toBeFalse();
});

it('closes a task, which keeps its hours counting', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    $task = Task::factory()->create(['project_id' => $project->id, 'name' => 'Made-up closable task']);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/close", [], ['HX-Request' => 'true'])->assertOk();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Closed)
        ->and($task->closed_by)->toBe($convenor->id)
        ->and($task->closed_at)->not->toBeNull()
        ->and($task->counts())->toBeTrue();
    $this->get('/work-hours/tasks')->assertDontSee('Made-up closable task');
});

it('gives a neighbour 403 on approve, decline, close and projects', function () {
    $project = Project::factory()->create();
    [$neighbour] = tlResident();
    $task = tlUnapproved($project, Contact::factory()->create());

    $this->actingAs($neighbour)->post("/work-hours/tasks/{$task->id}/approve")->assertForbidden();
    $this->actingAs($neighbour)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up'])->assertForbidden();
    $this->actingAs($neighbour)->post("/work-hours/tasks/{$task->id}/close")->assertForbidden();
    $this->actingAs($neighbour)->post('/work-hours/projects', ['group_id' => $project->group_id, 'name' => 'Made-up project'])->assertForbidden();
    $this->actingAs($neighbour)->post("/work-hours/projects/{$project->id}/complete")->assertForbidden();

    expect($task->fresh()->status)->toBe(TaskStatus::Listed)->and($task->fresh()->approved_at)->toBeNull();
});

it('gives the Auditor 403 on every POST, even as a convenor', function () {
    $project = Project::factory()->create();
    $auditor = tlConvenor($project->group, 'auditors');
    $task = tlUnapproved($project, Contact::factory()->create());

    $this->actingAs($auditor)->get('/work-hours/tasks')->assertOk();
    foreach ([
        ['/work-hours/projects', ['group_id' => $project->group_id, 'name' => 'Made-up project']],
        ["/work-hours/projects/{$project->id}/complete", []],
        ["/work-hours/projects/{$project->id}/tasks", ['name' => 'Made-up task']],
        ["/work-hours/tasks/{$task->id}/approve", []],
        ["/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up']],
        ["/work-hours/tasks/{$task->id}/close", []],
        ["/work-hours/tasks/{$task->id}/reopen", []],
        ["/work-hours/projects/{$project->id}/reopen", []],
    ] as [$url, $data]) {
        $this->actingAs($auditor)->post($url, $data)->assertForbidden();
    }

    expect(Task::query()->count())->toBe(1)->and(Project::query()->count())->toBe(1);
});

it('offers a convenor no button to complete a project here, only on the group\'s own page (#443)', function () {
    $group = Group::factory()->create();
    $convenor = GroupsFixture::convenor($group);
    Project::factory()->create(['group_id' => $group->id, 'name' => 'Reed beds']);

    $this->actingAs($convenor)->get('/work-hours/tasks')->assertOk()
        ->assertSee('Reed beds')->assertSee('Add a task')
        ->assertDontSee('Complete the project');
});

it('lets a convenor add and complete a project; a completed project\'s tasks leave the page', function () {
    $group = Group::factory()->create(['name' => 'Made-up gardeners']);
    $convenor = tlConvenor($group);

    $this->actingAs($convenor)->post('/work-hours/projects', ['group_id' => $group->id, 'name' => 'Made-up orchard'])->assertRedirectContains('/work-hours/tasks#project-');
    $project = Project::query()->where('name', 'Made-up orchard')->sole();
    expect($project->group_id)->toBe($group->id);
    Task::factory()->create(['project_id' => $project->id, 'name' => 'Made-up pruning']);

    $this->get('/work-hours/tasks')->assertSee('Made-up orchard')->assertSee('Made-up pruning');

    $this->post("/work-hours/projects/{$project->id}/complete")->assertRedirect("/work-hours/tasks#group-{$group->id}");

    $project->refresh();
    expect($project->completed_at)->not->toBeNull()->and($project->completed_by)->toBe($convenor->id);
    $this->get('/work-hours/tasks')->assertDontSee('Made-up orchard')->assertDontSee('Made-up pruning');
});

it('lets the Treasurer and Secretary review tasks in any group', function () {
    $project = Project::factory()->create();
    $task = tlUnapproved($project, Contact::factory()->create());
    $closing = tlUnapproved($project, Contact::factory()->create());
    [$secretary] = tlResident('admin-team');

    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->post("/work-hours/tasks/{$task->id}/approve")->assertRedirect("/work-hours/tasks#project-{$project->id}");
    $this->actingAs($secretary)->post("/work-hours/tasks/{$closing->id}/close")->assertRedirect("/work-hours/tasks#project-{$project->id}");

    expect($task->fresh()->approved_at)->not->toBeNull()->and($closing->fresh()->status)->toBe(TaskStatus::Closed);
});

it('refuses decline to a convenor once every entry is before the earliest recordable date, but not to the Treasurer', function () {
    WorkHoursRulesFixture::save(['wh.cutoff_days' => '30']);
    $this->travelTo('2027-02-05 10:00');
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    $task = tlUnapproved($project, Contact::factory()->create());
    Entry::factory()->create(['task_id' => $task->id, 'work_date' => '2026-12-20']);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up late'])->assertSessionHasErrors(['task' => 'Hours on this task can no longer be recorded, so only someone who reviews tasks can decline it now.']);
    expect($task->fresh()->status)->toBe(TaskStatus::Listed);

    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up late'])
        ->assertSessionHasNoErrors();
    expect($task->fresh()->status)->toBe(TaskStatus::Declined);
});

it('lets a convenor decline while an entry on the task can still be recorded', function () {
    WorkHoursRulesFixture::save(['wh.cutoff_days' => '30']);
    $this->travelTo('2027-01-20 10:00');
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    $task = tlUnapproved($project, Contact::factory()->create());
    Entry::factory()->create(['task_id' => $task->id, 'work_date' => '2026-12-20']);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up in time'])->assertSessionHasNoErrors();

    expect($task->fresh()->status)->toBe(TaskStatus::Declined);
});

it('refuses a task under a withdrawn project or a withdrawn group, and leaves only the Treasurer and Secretary managing a withdrawn group', function () {
    [$neighbour] = tlResident();
    $withdrawnProject = Project::factory()->create();
    $withdrawnProject->withdraw('Made-up mistake');
    $group = Group::factory()->create();
    $convenor = tlConvenor($group);
    $underWithdrawnGroup = Project::factory()->create(['group_id' => $group->id]);
    $group->withdraw('Made-up: group wound up');

    $this->actingAs($neighbour)->post("/work-hours/projects/{$withdrawnProject->id}/tasks", ['name' => 'Made-up task'])->assertSessionHasErrors('name');
    $this->actingAs($neighbour)->post("/work-hours/projects/{$underWithdrawnGroup->id}/tasks", ['name' => 'Made-up task'])->assertSessionHasErrors('name');

    expect(Task::query()->count())->toBe(0)
        ->and(Gate::forUser($convenor)->allows('manage-group-tasks', $group->fresh()))->toBeFalse()
        ->and(Gate::forUser(Contact::factory()->inGroup('finance-team')->create())->allows('manage-group-tasks', $group->fresh()))->toBeTrue()
        ->and(Gate::forUser(Contact::factory()->inGroup('admin-team')->create())->allows('manage-group-tasks', $group->fresh()))->toBeTrue();
    $this->actingAs($convenor)->post("/work-hours/projects/{$underWithdrawnGroup->id}/complete")->assertForbidden();
});

it('gives a convenor of another group 403 on approve, decline and close', function () {
    $project = Project::factory()->create();
    $otherConvenor = tlConvenor(Group::factory()->create());
    $task = tlUnapproved($project, Contact::factory()->create());

    $this->actingAs($otherConvenor)->post("/work-hours/tasks/{$task->id}/approve")->assertForbidden();
    $this->actingAs($otherConvenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up'])->assertForbidden();
    $this->actingAs($otherConvenor)->post("/work-hours/tasks/{$task->id}/close")->assertForbidden();

    expect($task->fresh()->status)->toBe(TaskStatus::Listed)->and($task->fresh()->approved_at)->toBeNull();
});

it('shows a too-long decline note in the row on an htmx request', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    $task = tlUnapproved($project, Contact::factory()->create());

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => str_repeat('a', 256), 'row' => 'review'], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('id="review-'.$task->id.'"', false)->assertSee('Keep the note to 255 characters.');
    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => str_repeat('a', 256)])->assertSessionHasErrors('note');

    expect($task->fresh()->status)->toBe(TaskStatus::Listed);
});

it('lets the Treasurer and Secretary review tasks and complete projects under a withdrawn group, but not its convenor', function () {
    $group = Group::factory()->create(['name' => 'Made-up wound-up group']);
    $convenor = tlConvenor($group);
    $project = Project::factory()->create(['group_id' => $group->id, 'name' => 'Made-up leftover project']);
    [$neighbour] = tlResident();
    $approving = tlUnapproved($project, $neighbour, ['name' => 'Made-up leftover task']);
    $declining = tlUnapproved($project, $neighbour);
    $closing = tlUnapproved($project, $neighbour);
    $group->withdraw('Made-up: group wound up');
    [$treasurer] = tlResident('finance-team');
    [$secretary] = tlResident('admin-team');

    $this->actingAs($convenor)->post("/work-hours/tasks/{$approving->id}/approve")->assertForbidden();
    $this->actingAs($convenor)->post("/work-hours/tasks/{$closing->id}/close")->assertForbidden();
    $this->actingAs($convenor)->post("/work-hours/projects/{$project->id}/complete")->assertForbidden();
    $this->actingAs($convenor)->get('/work-hours/tasks')->assertDontSee('Made-up leftover task');

    $this->actingAs($treasurer)->get('/work-hours/tasks')->assertSee('Not yet approved')->assertSee('Made-up leftover task')
        ->assertSee('hx-post="/work-hours/tasks/'.$approving->id.'/approve"', false);
    $this->actingAs($treasurer)->post("/work-hours/tasks/{$approving->id}/approve")->assertSessionHasNoErrors();
    $this->actingAs($treasurer)->post("/work-hours/tasks/{$declining->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();
    $this->actingAs($treasurer)->post("/work-hours/tasks/{$closing->id}/close")->assertSessionHasNoErrors();
    $this->actingAs($secretary)->post("/work-hours/projects/{$project->id}/complete")->assertSessionHasNoErrors();

    expect($approving->fresh()->approved_by)->toBe($treasurer->id)
        ->and($declining->fresh()->status)->toBe(TaskStatus::Declined)
        ->and($closing->fresh()->status)->toBe(TaskStatus::Closed)
        ->and($project->fresh()->completed_by)->toBe($secretary->id);
});

it('still refuses new tasks and projects under a withdrawn group, even to the Treasurer', function () {
    $group = Group::factory()->create();
    $project = Project::factory()->create(['group_id' => $group->id]);
    $group->withdraw('Made-up: group wound up');
    [$treasurer] = tlResident('finance-team');

    $this->actingAs($treasurer)->post("/work-hours/projects/{$project->id}/tasks", ['name' => 'Made-up task'])->assertSessionHasErrors('name');
    $this->actingAs($treasurer)->post('/work-hours/projects', ['group_id' => $group->id, 'name' => 'Made-up project'])->assertSessionHasErrors('group_id');

    expect(Task::query()->count())->toBe(0)->and(Project::query()->count())->toBe(1);
});

it('works out who manages each group once, not once per task', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    [$neighbour] = tlResident();
    foreach (range(1, 15) as $i) {
        Task::factory()->create(['project_id' => $project->id, 'name' => "Made-up approved task $i"]);
        tlUnapproved($project, $neighbour, ['name' => "Made-up new task $i"]);
    }

    $this->actingAs($convenor);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get('/work-hours/tasks')->assertOk()->assertSee('Made-up new task 15');
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBeLessThan(20);
});

it('refuses decline to a convenor when the task\'s earliest entry can no longer be recorded, even with recent entries (#199)', function () {
    WorkHoursRulesFixture::save(['wh.cutoff_days' => '30']);
    $this->travelTo('2027-01-20 10:00');
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    $task = tlUnapproved($project, Contact::factory()->create());
    Entry::factory()->create(['task_id' => $task->id, 'work_date' => '2026-03-10']);
    Entry::factory()->create(['task_id' => $task->id, 'work_date' => '2027-01-15']);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up'])
        ->assertSessionHasErrors(['task' => 'Hours on this task can no longer be recorded, so only someone who reviews tasks can decline it now.']);
    expect($task->fresh()->status)->toBe(TaskStatus::Listed);
});

it('lets someone who reviews tasks put a declined task back on the list, audited; nobody else (#199)', function () {
    WorkHoursRulesFixture::save();
    $this->travelTo('2027-01-20 10:00');
    $project = Project::factory()->create(['name' => 'Made-up mowing project']);
    $convenor = tlConvenor($project->group);
    $task = tlUnapproved($project, Contact::factory()->create(), ['name' => 'Made-up mowing']);
    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up slip'])->assertSessionHasNoErrors();
    expect($task->fresh()->status)->toBe(TaskStatus::Declined);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/reinstate")->assertForbidden();
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($treasurer)->get('/work-hours/tasks')->assertSee('Declined tasks')->assertSee('Made-up mowing')->assertSee('Made-up slip');
    $this->actingAs($convenor)->get('/work-hours/tasks')->assertDontSee('Declined tasks');

    $this->actingAs($treasurer)->post("/work-hours/tasks/{$task->id}/reinstate")->assertRedirect("/work-hours/tasks#project-{$project->id}");

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Listed)
        ->and($task->declined_at)->toBeNull()
        ->and($task->counts())->toBeTrue()
        ->and(AuditEntry::query()->where('subject_type', Task::class)->where('subject_id', $task->id)->where('action', 'update')->count())->toBe(2);

    // Only a declined task is put back.
    $this->actingAs($treasurer)->post("/work-hours/tasks/{$task->id}/reinstate")->assertSessionHasErrors('task');
});

it('gives the review forms a plain POST fallback, which takes a step and goes back to the list without htmx (#213)', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    [$neighbour] = tlResident();
    $approve = tlUnapproved($project, $neighbour, ['name' => 'Made-up fallback task']);
    $decline = tlUnapproved($project, $neighbour, ['name' => 'Made-up declined task']);

    $html = $this->actingAs($convenor)->get('/work-hours/tasks')->assertOk()->getContent();
    preg_match_all('/<form\b[^>]*\bhx-post="[^"]*"[^>]*>\s*<input type="hidden" name="_token"/', $html, $withToken);
    preg_match_all('/<form\b[^>]*\bhx-post="[^"]*"[^>]*>/', $html, $all);
    expect($all[0])->not->toBeEmpty()
        ->and(count($withToken[0]))->toBe(count($all[0]));
    foreach ($all[0] as $form) {
        expect($form)->toContain('method="POST"')->toContain('hx-disabled-elt="find button"')
            ->toMatch('/action="([^"]+)"[^>]*hx-post="\1"/');
    }

    $this->actingAs($convenor)->post("/work-hours/tasks/{$approve->id}/approve")
        ->assertRedirect("/work-hours/tasks#project-{$project->id}");
    $this->actingAs($convenor)->post("/work-hours/tasks/{$decline->id}/decline", ['note' => 'Made-up: not group work'])
        ->assertRedirect("/work-hours/tasks#project-{$project->id}");
    $this->actingAs($convenor)->post("/work-hours/tasks/{$approve->id}/close")
        ->assertRedirect("/work-hours/tasks#project-{$project->id}");

    expect($approve->fresh()->status)->toBe(TaskStatus::Closed)
        ->and($decline->fresh()->status)->toBe(TaskStatus::Declined);
});

it('shows a refused htmx step as an alert in the row, and a refused plain step as a form error (#213)', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    [$neighbour] = tlResident();
    $task = tlUnapproved($project, $neighbour);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => ' '], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('<p role="alert" tabindex="-1"', false);
    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => ' '])
        ->assertSessionHasErrors();
});

it('offers a convenor no approve or decline on a task they added, in the list and in the htmx row (#220)', function () {
    $project = Project::factory()->create();
    $convenor = tlConvenor($project->group);
    $other = tlConvenor($project->group);
    $own = tlUnapproved($project, $convenor);
    $theirs = tlUnapproved($project, $other);

    $page = $this->actingAs($convenor)->get('/work-hours/tasks')->assertOk()
        ->assertSee('You added this task, so another member of the group approves it.')
        ->assertSee("/work-hours/tasks/{$theirs->id}/approve", false)
        ->assertDontSee("/work-hours/tasks/{$own->id}/approve", false)
        ->assertDontSee("/work-hours/tasks/{$own->id}/decline", false);
    expect($page->getContent())->toContain("/work-hours/tasks/{$own->id}/close");

    // The single row an htmx step sends back asks the gate itself: the approved task still offers decline and close.
    $this->actingAs($convenor)->withHeader('HX-Request', 'true')->post("/work-hours/tasks/{$theirs->id}/approve", ['row' => 'task'])
        ->assertOk()->assertSee('Approved')->assertDontSee("/work-hours/tasks/{$theirs->id}/approve", false)
        ->assertSee("/work-hours/tasks/{$theirs->id}/decline", false)->assertSee("/work-hours/tasks/{$theirs->id}/close", false);
});

it('shows no card for a group without an open project, not even to its convenor, who can still add one', function () {
    $busy = Group::factory()->create(['name' => 'Made-up orchardists']);
    $quiet = Group::factory()->create(['name' => 'Made-up beekeepers']);
    Project::factory()->create(['group_id' => $busy->id, 'name' => 'Made-up orchard']);
    $convenor = tlConvenor($quiet);

    $this->actingAs($convenor)->get('/work-hours/tasks')
        ->assertOk()
        ->assertSee('id="group-'.$busy->id.'"', false)
        ->assertDontSee('id="group-'.$quiet->id.'"', false)
        ->assertDontSee('No projects yet')
        // The new-project form still offers the group.
        ->assertSee('<option value="'.$quiet->id.'"', false);
});

it('asks why a task is declined in a pop-up that a Decline button opens, not in the row', function () {
    $group = Group::factory()->create();
    $project = Project::factory()->create(['group_id' => $group->id]);
    [$neighbour] = tlResident();
    $task = tlUnapproved($project, $neighbour, ['name' => 'Made-up hedge']);

    $html = $this->actingAs(tlConvenor($group))->get('/work-hours/tasks')->assertOk()->getContent();

    $dialog = "decline-task-{$task->id}";
    expect($html)->toContain("data-dialog-open=\"{$dialog}\"")
        ->and($html)->toContain("<dialog id=\"{$dialog}\"")
        ->and($html)->toContain('Decline “Made-up hedge”');
    // The reason field sits in the pop-up only.
    $row = Str::between($html, "<tr id=\"task-{$task->id}\"", '</tr>');
    expect(Str::before($row, '<dialog'))->not->toContain('name="note"')
        ->and(Str::after($row, '<dialog'))->toContain('name="note"');
});

it('adds a task through a pop-up that an Add a task button opens, and opens it again on a refused one', function () {
    $group = Group::factory()->create();
    $project = Project::factory()->create(['group_id' => $group->id, 'name' => 'Made-up orchard']);
    [$neighbour] = tlResident();

    $html = $this->actingAs($neighbour)->get('/work-hours/tasks')->assertOk()->getContent();

    $dialog = "add-task-{$project->id}";
    expect($html)->toContain("data-dialog-open=\"{$dialog}\"")
        ->and($html)->toContain('Add a task to “Made-up orchard”');
    // The task fields sit in the pop-up only.
    $card = Str::between($html, "id=\"project-{$project->id}\"", '</dialog>');
    expect(Str::before($card, '<dialog'))->not->toContain('name="scope"')
        ->and(Str::after($card, '<dialog'))->toContain('name="scope"');

    $this->followingRedirects()->from('/work-hours/tasks')
        ->post("/work-hours/projects/{$project->id}/tasks", ['name' => '', 'scope' => 'Made-up typed scope', 'dialog' => $dialog])
        ->assertOk()
        ->assertSee("<dialog id=\"{$dialog}\" data-open-on-load", false)
        ->assertSee('Give the task a name.')
        ->assertSee('value="Made-up typed scope"', false);
});

it('keeps the add a project form behind a button and opens it again when a save is refused', function () {
    $group = Group::factory()->create(['name' => 'Made-up gardeners']);
    $this->actingAs(tlConvenor($group));

    $html = $this->get('/work-hours/tasks')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="add-project"')
        ->and(Str::before($html, '<dialog id="add-project"'))->not->toContain('name="group_id"');
    $this->followingRedirects()->from('/work-hours/tasks')->post('/work-hours/projects', ['group_id' => $group->id, 'name' => '', 'dialog' => 'add-project'])
        ->assertOk()->assertSee('<dialog id="add-project" data-open-on-load', false);
});
