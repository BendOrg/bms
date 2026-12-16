<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\WorkHours\Board\BoardJobs;
use Modules\WorkHours\Entries\EntryRules;
use Modules\WorkHours\Entries\Hours;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\ProjectLists;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    RulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array<string, list<string>> the messages the input fails with */
function wiErrors(array $input): array
{
    try {
        EntryRules::check($input);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

it('writes hours and dollars one way (#207)', function () {
    expect(Hours::format(2.0))->toBe('2')
        ->and(Hours::format(2.5))->toBe('2.5')
        ->and(Hours::format(2.25))->toBe('2.25')
        ->and(Hours::format(1234.5))->toBe('1234.5')
        ->and(Hours::money(1234.5))->toBe('$1,234.50')
        ->and(Hours::money(0))->toBe('$0.00');
});

it('states the rules of a line of hours once, with the form\'s words (#207)', function () {
    $line = ['task_id' => 1, 'work_date' => '2027-01-15', 'hours' => '2.5'];

    expect(wiErrors($line))->toBe([])
        ->and(wiErrors(['work_date' => '2027-02-30'] + $line))->toBe(['work_date' => ['Give the date the work was done.']])
        ->and(wiErrors(['hours' => 'two'] + $line))->toBe(['hours' => ['Give the hours as a number, for example 2.5.']])
        ->and(wiErrors(['hours' => '0'] + $line))->toBe(['hours' => ['The hours must be more than 0.']])
        ->and(wiErrors(['hours' => '1.255'] + $line))->toBe(['hours' => ['Give the hours with at most two decimals.']])
        ->and(wiErrors(['hours' => ' 2.5 '] + $line))->toBe([])
        ->and(wiErrors(['hours' => 2.5] + $line))->toBe([])
        ->and(wiErrors(['note' => str_repeat('x', 256)] + $line))->toBe(['note' => ['Keep the note to 255 characters.']]);

    $new = ['project_id' => 1, 'work_date' => '2027-01-15', 'hours' => '1'];
    expect(EntryRules::wantsNewTask($new))->toBeTrue()
        ->and(EntryRules::wantsNewTask(['task_id' => 'new']))->toBeTrue()
        ->and(EntryRules::wantsNewTask(['task_id' => '7']))->toBeFalse()
        ->and(wiErrors($new))->toBe(['new_task_name' => ['Give the new task a name of up to 160 characters.']])
        ->and(wiErrors(['new_task_name' => 'Made-up', 'new_task_scope' => str_repeat('x', 401)] + $new))->toBe(['new_task_scope' => ['Keep the scope to 400 characters.']]);
});

it('gives the record form the same words from its form request (#207)', function () {
    $user = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    $task = Task::factory()->approved()->create();

    $this->actingAs($user)->post('/work-hours/record', ['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '1.255'])
        ->assertSessionHasErrors(['hours' => 'Give the hours with at most two decimals.']);
    $this->actingAs($user)->post('/work-hours/record', ['task_id' => 'new', 'project_id' => $task->project_id, 'work_date' => '2027-01-15', 'hours' => '1'])
        ->assertSessionHasErrors(['new_task_name' => 'Give the new task a name of up to 160 characters.']);
});

it('checks a board posting with the form\'s rules when it comes from elsewhere too (#207)', function () {
    $user = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    $group = Group::factory()->create();

    expect(fn () => app(BoardJobs::class)->post($user, $group, null, str_repeat('x', 161), null, null, null))
        ->toThrow(ValidationException::class, 'Say what the job is in up to 160 characters.');
    expect(fn () => app(BoardJobs::class)->post($user, $group, null, 'Made-up job', null, 0.0, null))
        ->toThrow(ValidationException::class, 'Give the estimated hours as a number more than 0, for example 2.5, or leave it empty.');
    expect(fn () => app(BoardJobs::class)->post($user, $group, null, 'Made-up job', null, null, '2027-01-19'))
        ->toThrow(ValidationException::class, 'The date it is needed by cannot be in the past.');

    $job = app(BoardJobs::class)->post($user, $group, null, '  Made-up job  ', ' ', 2.5, '2027-01-21');
    expect($job->task->name)->toBe('Made-up job')->and($job->details)->toBeNull()->and($job->needed_by->toDateString())->toBe('2027-01-21');
});

it('lists the open projects of the groups, with or without their open tasks (#207)', function () {
    $group = Group::factory()->create();
    $open = Project::factory()->create(['group_id' => $group->id, 'name' => 'Made-up B']);
    Project::factory()->create(['group_id' => $group->id, 'name' => 'Made-up A', 'completed_at' => now()]);
    Task::factory()->create(['project_id' => $open->id]);
    Task::factory()->declined()->create(['project_id' => $open->id]);

    $lists = ProjectLists::open(collect([$group]));
    expect($lists->keys()->all())->toBe([$group->id])
        ->and($lists[$group->id]->pluck('name')->all())->toBe(['Made-up B'])
        ->and($lists[$group->id]->first()->tasks)->toHaveCount(1)
        ->and(ProjectLists::open(collect([$group]), withTasks: false)[$group->id]->first()->relationLoaded('tasks'))->toBeFalse();
});
