<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;

uses(RefreshDatabase::class);

it('reads a task\'s status and a board job\'s state as enums, and stores their plain values (#205)', function () {
    $task = Task::factory()->declined()->create();
    $job = BoardJob::factory()->create();

    expect($task->fresh()->status)->toBe(TaskStatus::Declined)
        ->and($job->fresh()->state)->toBe(JobState::Open)
        ->and($task->fresh()->getRawOriginal('status'))->toBe('declined')
        ->and($job->fresh()->getRawOriginal('state'))->toBe('open');
});

it('queries by the enums', function () {
    Task::factory()->create();
    Task::factory()->closed()->create();

    expect(Task::query()->where('status', TaskStatus::Closed)->count())->toBe(1)
        ->and(Task::query()->open()->count())->toBe(1);
});

it('keeps the plain value in the audit trail', function () {
    $task = Task::factory()->create();
    $task->status = TaskStatus::Closed;
    $task->save();

    $entry = AuditEntry::query()->where('subject_type', Task::class)->where('subject_id', $task->id)->latest('id')->first();
    expect($entry->before_values['status'])->toBe('listed')
        ->and($entry->after_values['status'])->toBe('closed');
});
