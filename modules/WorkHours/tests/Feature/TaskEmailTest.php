<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupRole;
use Modules\WorkHours\Mail\TaskAdded;
use Modules\WorkHours\Mail\TaskDeclined;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskNotifier;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
});

/** @return array{0: Contact, 1: Contact} */
function teResident(string $level = 'residents', string $name = 'Made-up Neighbour'): array
{
    $user = Contact::factory()->inGroup($level)->create(['first_name' => Str::beforeLast($name, ' '), 'last_name' => Str::afterLast($name, ' ')]);
    $person = $user;

    return [$user, $person];
}

function teConvenor(Group $group): Contact
{
    [$user, $person] = teResident();
    GroupsFixture::convenor($group, $person);

    return $user;
}

it('emails both convenors about a neighbour\'s task, and not the adder', function () {
    $group = Group::factory()->create(['name' => 'Made-up gardeners']);
    $project = Project::factory()->create(['group_id' => $group->id, 'name' => 'Made-up orchard']);
    $first = teConvenor($group);
    $second = teConvenor($group);
    // Stepped down yesterday.
    [$retired] = teResident();
    GroupRole::factory()->create(['contact_id' => $retired->id, 'group_id' => $group->id, 'from_date' => now()->subMonth()->toDateString(), 'until_date' => now()->subDay()->toDateString()]);
    [$adder] = teResident(name: 'Made-up Adder');

    $this->actingAs($adder)->post("/work-hours/projects/{$project->id}/tasks", ['name' => 'Made-up pruning', 'scope' => 'Only the old trees']);
    $task = Task::query()->where('name', 'Made-up pruning')->sole();

    Mail::assertSent(TaskAdded::class, 2);
    Mail::assertSent(TaskAdded::class, fn (TaskAdded $m) => $m->hasTo($first->email));
    Mail::assertSent(TaskAdded::class, fn (TaskAdded $m) => $m->hasTo($second->email));
    Mail::assertNotSent(TaskAdded::class, fn (TaskAdded $m) => $m->hasTo($adder->email) || $m->hasTo($retired->email));

    $html = (new TaskAdded($task))->render();
    expect($html)->toContain('when a group has no other convenor')->not->toContain('secretary');
    expect($html)->toContain('Made-up pruning')
        ->toContain('Made-up gardeners')
        ->toContain('Made-up orchard')
        ->toContain('Made-up Adder')
        ->toContain('Only the old trees')
        ->toContain('/work-hours/tasks#task-'.$task->id);
});

it('sends nothing for a task a convenor adds', function () {
    $project = Project::factory()->create();
    $convenor = teConvenor($project->group);
    teConvenor($project->group);

    $this->actingAs($convenor)->post("/work-hours/projects/{$project->id}/tasks", ['name' => 'Made-up convenor task']);

    expect(Task::query()->count())->toBe(1);
    Mail::assertNothingSent();
});

it('emails the Secretary when the group has no convenor', function () {
    $project = Project::factory()->create();
    $secretary = Contact::factory()->inGroup('admin-team')->create();
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    [$adder] = teResident();

    $this->actingAs($adder)->post("/work-hours/projects/{$project->id}/tasks", ['name' => 'Made-up orphan task']);

    Mail::assertSent(TaskAdded::class, 1);
    Mail::assertSent(TaskAdded::class, fn (TaskAdded $m) => $m->hasTo($secretary->email));
    Mail::assertNotSent(TaskAdded::class, fn (TaskAdded $m) => $m->hasTo($treasurer->email));
});

it('emails the Secretary when the group\'s only convenor added the task', function () {
    $project = Project::factory()->create();
    $convenor = teConvenor($project->group);
    $secretary = Contact::factory()->inGroup('admin-team')->create();
    $task = Task::factory()->create(['project_id' => $project->id, 'added_by' => $convenor->id, 'approved_by' => null, 'approved_at' => null]);

    $notifier = app(TaskNotifier::class);
    expect($notifier->recipients($project->group, $convenor)->pluck('id')->all())->toBe([$secretary->id]);

    $notifier->added($task);

    Mail::assertSent(TaskAdded::class, 1);
    Mail::assertSent(TaskAdded::class, fn (TaskAdded $m) => $m->hasTo($secretary->email));
});

it('leaves out convenors without a log-in', function () {
    $group = Group::factory()->create();
    $withLogin = teConvenor($group);
    $noLogin = Contact::factory()->withoutLogin()->create();
    GroupsFixture::convenor($group, $noLogin);

    expect(app(TaskNotifier::class)->recipients($group, Contact::factory()->create())->pluck('id')->all())->toBe([$withLogin->id]);
});

it('emails the people with hours on a declined task', function () {
    WorkHoursRulesFixture::save();
    $project = Project::factory()->create();
    $convenor = teConvenor($project->group);
    $task = Task::factory()->create(['project_id' => $project->id, 'added_by' => Contact::factory()->create()->id, 'approved_by' => null, 'approved_at' => null, 'name' => 'Made-up declined task']);
    [$workerA, $personA] = teResident();
    [$workerB, $personB] = teResident();
    [$withdrawnWorker, $withdrawnPerson] = teResident();
    $noLogin = Contact::factory()->withoutLogin()->create();
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $personA->id, 'work_date' => now()->toDateString()]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $personA->id, 'work_date' => now()->toDateString()]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $personB->id, 'work_date' => now()->toDateString()]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $noLogin->id, 'work_date' => now()->toDateString()]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $withdrawnPerson->id, 'work_date' => now()->toDateString()])->withdraw('Made-up mistake');

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();

    // A contact without a log-in still gets notices about their own hours when they have an email.
    Mail::assertSent(TaskDeclined::class, 3);
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($workerA->email));
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($workerB->email));
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($noLogin->email));
    Mail::assertNotSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($withdrawnWorker->email));

    expect((new TaskDeclined($task->fresh()))->render())->toContain('Made-up declined task')->toContain('Made-up: not group work');
});

it('emails the person credited with hours on a declined task', function () {
    WorkHoursRulesFixture::save();
    $project = Project::factory()->create();
    $convenor = teConvenor($project->group);
    $task = Task::factory()->create(['project_id' => $project->id, 'added_by' => Contact::factory()->create()->id]);
    $worker = Contact::factory()->withoutLogin()->create();
    [$credited, $creditedPerson] = teResident();
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $worker->id, 'credit_contact_id' => $creditedPerson->id, 'work_date' => now()->toDateString()]);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();

    Mail::assertSent(TaskDeclined::class, 2);
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($credited->email));
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($worker->email));
});

it('escapes markdown that people type into task names, scopes and notes', function () {
    $project = Project::factory()->create();
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'name' => '[x](https://example.test)',
        'scope' => '[Log in again](https://example.test/login)',
        'status' => 'declined',
        'note' => '![t](https://example.test/p.png)',
    ]);

    foreach ([(new TaskAdded($task))->render(), (new TaskDeclined($task))->render()] as $html) {
        expect($html)->not->toMatch('/<a [^>]*href="https:\/\/example\.test/')
            ->and($html)->not->toMatch('/<img [^>]*src="https:\/\/example\.test/');
    }
    expect((new TaskAdded($task))->render())->toContain('example.test');
});

it('sends no task mail when the entry it was added for fails to save', function () {
    // A member of the group may add a task approved while the policy says "yes"; the mail goes only when a convenor must approve.
    WorkHoursRulesFixture::save(['wh.member_tasks_approved' => 'no'], '2027-01-01');
    $this->travelTo('2027-01-20 10:00');
    $project = Project::factory()->create();
    teConvenor($project->group);
    [$neighbour] = teResident();
    GroupsFixture::member($project->group, $neighbour, '2020-01-01');
    Entry::creating(fn () => throw new RuntimeException('Made-up failure after the task was added'));
    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($neighbour)->post('/work-hours/record', [
        'task_id' => 'new', 'project_id' => $project->id, 'new_task_name' => 'Made-up new task',
        'work_date' => '2027-01-15', 'hours' => '2',
    ]))->toThrow(RuntimeException::class, 'Made-up failure');

    Mail::assertNothingSent();
    expect(Task::query()->count())->toBe(0);
});

it('links the declined-task mail to My hours, where the entry shows the note', function () {
    $task = Task::factory()->declined()->create(['note' => 'Made-up: not group work']);

    $html = (new TaskDeclined($task))->render();

    expect($html)->toContain('/work-hours"')->toContain('Open my hours')->not->toContain('/work-hours/tasks');
});
