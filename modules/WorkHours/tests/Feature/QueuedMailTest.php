<?php

use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Mail\SendWorkHoursMail;
use Modules\WorkHours\Mail\TaskDeclined;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\WorkHoursRulesFixture;

it('puts task mails on the queue, one per recipient, and sends nothing in the request', function () {
    Queue::fake();
    Mail::fake();
    WorkHoursRulesFixture::save();
    $task = Task::factory()->create();
    [$first, $second] = Contact::factory()->inGroup('residents')->count(2)->create()->all();
    foreach ([$first, $second, $second] as $worker) {
        Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $worker->id, 'credit_contact_id' => $worker->id, 'work_date' => now()->toDateString()]);
    }

    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())
        ->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();

    Mail::assertNothingSent();
    Queue::assertPushed(SendWorkHoursMail::class, 2);
    foreach ([$first, $second] as $to) {
        Queue::assertPushed(SendWorkHoursMail::class, fn (SendWorkHoursMail $job) => $job->to->is($to) && $job->mail instanceof TaskDeclined);
    }
    expect(new SendWorkHoursMail($first, new TaskDeclined($task), $task, 'task_mail_failed', 'x'))->toBeInstanceOf(ShouldQueueAfterCommit::class);
});

it('keeps names and addresses out of the queued job', function () {
    $project = Project::factory()->create();
    $mum = Contact::factory()->inGroup('residents')->create(['first_name' => 'Madeupmum', 'email' => 'madeup-mum@example.test']);
    $child = Contact::factory()->child($mum)->create(['first_name' => 'Madeupkid', 'last_name' => 'Kidd']);
    $task = Task::factory()->create(['project_id' => $project->id, 'name' => 'Made-up task']);

    $payload = serialize(new SendWorkHoursMail($mum, new TaskDeclined($task, own: false, lookedAfter: [$child], pages: [$child]), $task, 'task_mail_failed', 'x'));

    expect($payload)->not->toContain('madeup-mum@example.test')->not->toContain('Madeupmum')->not->toContain('Madeupkid');

    $restored = unserialize($payload);
    expect($restored->mail->render())->toContain('Madeupkid Kidd');
});

it('sends the mail when the queue runs it', function () {
    Mail::fake();
    $task = Task::factory()->create();
    $to = Contact::factory()->inGroup('residents')->create();

    (new SendWorkHoursMail($to, new TaskDeclined($task), $task, 'task_mail_failed', 'x'))->handle();

    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($to->email));
});

it('audits a mail that fails, and a job that dies, without the address in the text', function () {
    $task = Task::factory()->create();
    $to = Contact::factory()->inGroup('residents')->create();
    $job = new SendWorkHoursMail($to, new TaskDeclined($task), $task, 'task_mail_failed', 'Task mail to {email} about task #'.$task->id.' failed');

    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));
    $job->handle();
    $job->failed(new RuntimeException('worker killed'));

    $entries = AuditEntry::query()->where('module', 'workhours')->where('action', 'task_mail_failed')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries->first()->subject_id)->toBe($task->id)
        ->and($entries->pluck('description')->implode(' '))->not->toContain($to->email);
});
