<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Mail\TaskDeclined;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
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

it('emails the people with hours on a declined task', function () {
    WorkHoursRulesFixture::save();
    $project = Project::factory()->create();
    $officer = Contact::factory()->inGroup('finance-team')->create();
    $task = Task::factory()->create(['project_id' => $project->id, 'added_by' => Contact::factory()->create()->id, 'name' => 'Made-up declined task']);
    [$workerA, $personA] = teResident();
    [$workerB, $personB] = teResident();
    [$withdrawnWorker, $withdrawnPerson] = teResident();
    $noLogin = Contact::factory()->withoutLogin()->create();
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $personA->id, 'work_date' => now()->toDateString()]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $personA->id, 'work_date' => now()->toDateString()]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $personB->id, 'work_date' => now()->toDateString()]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $noLogin->id, 'work_date' => now()->toDateString()]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $withdrawnPerson->id, 'work_date' => now()->toDateString()])->withdraw('Made-up mistake');

    $this->actingAs($officer)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();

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
    $officer = Contact::factory()->inGroup('finance-team')->create();
    $task = Task::factory()->create(['project_id' => $project->id, 'added_by' => Contact::factory()->create()->id]);
    $worker = Contact::factory()->withoutLogin()->create();
    [$credited, $creditedPerson] = teResident();
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $worker->id, 'credit_contact_id' => $creditedPerson->id, 'work_date' => now()->toDateString()]);

    $this->actingAs($officer)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();

    Mail::assertSent(TaskDeclined::class, 2);
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($credited->email));
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($worker->email));
});

it('escapes markdown that people type into task names and notes', function () {
    $project = Project::factory()->create();
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'name' => '[x](https://example.test)',
        'status' => 'declined',
        'note' => '![t](https://example.test/p.png)',
    ]);

    $html = (new TaskDeclined($task))->render();
    expect($html)->not->toMatch('/<a [^>]*href="https:\/\/example\.test/')
        ->and($html)->not->toMatch('/<img [^>]*src="https:\/\/example\.test/')
        ->and($html)->toContain('example.test');
});

it('links the declined-task mail to My hours, where the entry shows the note', function () {
    $task = Task::factory()->declined()->create(['note' => 'Made-up: not group work']);

    $html = (new TaskDeclined($task))->render();

    expect($html)->toContain('/work-hours"')->toContain('Open my hours')->not->toContain('/work-hours/tasks');
});
