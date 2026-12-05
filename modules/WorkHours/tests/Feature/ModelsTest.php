<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;

uses(RefreshDatabase::class);

dataset('models', [
    'project' => [Project::class],
    'task' => [Task::class],
    'entry' => [Entry::class],
    'exemption' => [Exemption::class],
    'paper sheet' => [PaperSheet::class],
    'board job' => [BoardJob::class],
]);

it('creates a row from each factory', function (string $model) {
    $record = $model::factory()->create();

    expect($record->exists)->toBeTrue()
        ->and($model::count())->toBe(1);
})->with('models');

it('never deletes a record', function (string $model) {
    $record = $model::factory()->create();

    expect(fn () => $record->delete())->toThrow(LogicException::class);
    expect($model::count())->toBe(1);
})->with('models');

it('withdraws a record with a reason and writes an audit entry', function (string $model) {
    $record = $model::factory()->create();

    $record->withdraw('x');

    expect($record->fresh()->withdrawal_reason)->toBe('x')
        ->and($model::current()->count())->toBe(0)
        ->and(AuditEntry::where('module', 'workhours')->where('action', 'withdraw')->count())->toBe(1);
})->with('models');

it('counts hours on listed and closed tasks only', function () {
    expect(Task::factory()->create()->counts())->toBeTrue()
        ->and(Task::factory()->closed()->create()->counts())->toBeTrue()
        ->and(Task::factory()->declined()->create()->counts())->toBeFalse();

    $withdrawn = Task::factory()->create();
    $withdrawn->withdraw('Added twice');
    expect($withdrawn->counts())->toBeFalse();
});

it('offers only listed, current, non-board tasks of open projects', function () {
    $open = Task::factory()->create();
    Task::factory()->declined()->create();
    Task::factory()->closed()->create();
    Task::factory()->board()->create();
    Task::factory()->create()->withdraw('Added twice');
    $done = Task::factory()->create();
    $done->project->forceFill(['completed_at' => now()])->save();
    $gone = Task::factory()->create();
    $gone->project->withdraw('Wrong group');

    expect(Task::open()->pluck('id')->all())->toBe([$open->id]);
});

it('casts hours to a float and links an entry to its task and people', function () {
    $entry = Entry::factory()->create(['hours' => '2.50']);
    $entry = $entry->fresh();

    expect($entry->hours)->toBeFloat()->toBe(2.5)
        ->and($entry->task)->toBeInstanceOf(Task::class)
        ->and($entry->worker->id)->not->toBeNull()
        ->and($entry->creditTo->id)->not->toBeNull()
        ->and($entry->task->entries->first()->id)->toBe($entry->id);
});

it('links a board job to its task', function () {
    $job = BoardJob::factory()->create();

    expect($job->task->boardJob->id)->toBe($job->id)
        ->and($job->task->is_board)->toBeTrue();
});
