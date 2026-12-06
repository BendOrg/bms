<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Person;
use Modules\WorkHours\Entries\DoubleCheck;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    RulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: Contact, 1: Person} */
function dblResident(AccessLevel $level = AccessLevel::Neighbour): array
{
    $user = Contact::factory()->level($level)->create();
    $person = Person::factory()->create(['user_id' => $user->id, 'email' => $user->email, 'details_confirmed_at' => now(), 'first_name' => 'Madeup', 'last_name' => 'Doubler']);

    return [$user, $person];
}

function dblEntry(Person $worker, Task $task, float $hours, array $attributes = []): Entry
{
    return Entry::factory()->create(array_merge([
        'worker_person_id' => $worker->id, 'credit_person_id' => $worker->id, 'task_id' => $task->id,
        'work_date' => '2027-01-15', 'hours' => $hours,
    ], $attributes));
}

/** @return list<string> */
function dblReasons(Person $worker, Task $task, float $hours, ?Person $credit = null): array
{
    return app(DoubleCheck::class)->reasons($worker->id, ($credit ?? $worker)->id, CarbonImmutable::parse('2027-01-15'), $task->id, $hours);
}

it('finds no reason for a fresh line, another task, another day or a withdrawn entry', function () {
    [, $person] = dblResident();
    $task = Task::factory()->create();
    dblEntry($person, Task::factory()->create(), 2);
    dblEntry($person, $task, 2, ['work_date' => '2027-01-14']);
    dblEntry($person, $task, 2)->withdraw('Made-up: wrong line');

    expect(dblReasons($person, $task, 2))->toBe([]);
});

it('warns about exactly the same line', function () {
    [, $person] = dblResident();
    $task = Task::factory()->create();
    dblEntry($person, $task, 2);

    expect(dblReasons($person, $task, 2))->toBe(['This exact line, 2 h on the same task and day, is already recorded (online).']);
});

it('warns about different hours on the same task and day, naming the paper sheet', function () {
    [, $person] = dblResident();
    $task = Task::factory()->create();
    dblEntry($person, $task, 2);
    $sheet = PaperSheet::factory()->create(['ref' => 'P-2027-004']);
    dblEntry($person, $task, 1.5, ['paper_sheet_id' => $sheet->id]);

    expect(dblReasons($person, $task, 3))->toBe([
        '2 h on the same task and day are already recorded (online) – a correction, or extra time?',
        '1.5 h on the same task and day are already recorded (paper sheet P-2027-004) – a correction, or extra time?',
    ]);
});

it('warns when someone else recorded the task and day for this person', function () {
    [, $person] = dblResident();
    $partner = Person::factory()->create();
    $task = Task::factory()->create();
    dblEntry($partner, $task, 2, ['credit_person_id' => $person->id]);

    expect(dblReasons($person, $task, 2))->toBe(['Someone else already recorded 2 h on the same task and day for this person (online).']);
});

it('warns when the day total with this line is above the maximum', function () {
    [, $person] = dblResident();
    dblEntry($person, Task::factory()->create(), 10);

    expect(dblReasons($person, Task::factory()->create(), 7))
        ->toBe(['With this line, 17 h would be recorded for this day, more than the 16 h allowed for one day.'])
        ->and(dblReasons($person, Task::factory()->create(), 6))->toBe([]);
});

it('refuses a line with a reason until "these are not doubles" is ticked, then stores who confirmed it', function () {
    [$user, $person] = dblResident();
    $task = Task::factory()->create();
    dblEntry($person, $task, 2);
    $input = ['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '2', 'note' => 'Made-up second go'];

    $this->actingAs($user)->post('/work-hours/record', $input)->assertSessionHasErrors('doubles');
    expect(Entry::query()->count())->toBe(1);

    $this->actingAs($user)->from('/work-hours/record')->followingRedirects()->post('/work-hours/record', $input)
        ->assertSee('This exact line, 2 h on the same task and day, is already recorded (online).')
        ->assertSee('These are not doubles')
        ->assertSee('Made-up second go');

    $this->actingAs($user)->post('/work-hours/record', $input + ['not_a_double' => '1'])->assertSessionHasNoErrors();

    $entry = Entry::query()->latest('id')->first();
    expect(Entry::query()->count())->toBe(2)
        ->and($entry->double_confirmed_by)->toBe($user->id)
        ->and(Entry::query()->oldest('id')->first()->double_confirmed_by)->toBeNull();
});

it('refuses a day total above the maximum even with the tick', function () {
    [$user, $person] = dblResident();
    dblEntry($person, Task::factory()->create(), 10);
    $input = ['task_id' => Task::factory()->create()->id, 'work_date' => '2027-01-15', 'hours' => '7', 'not_a_double' => '1'];

    $this->actingAs($user)->post('/work-hours/record', $input)->assertSessionHasErrors(['hours', 'doubles']);
    $this->actingAs($user)->from('/work-hours/record')->followingRedirects()->post('/work-hours/record', $input)
        ->assertSee('With this line, 17 h would be recorded for this day, more than the 16 h allowed for one day.')
        ->assertDontSee('These are not doubles');

    expect(Entry::query()->count())->toBe(1);
});

it('lists a pair on the doubles page, and "keep all" takes it off the list', function () {
    $bookkeeper = Contact::factory()->level(AccessLevel::Bookkeeper)->create();
    $person = Person::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Twice']);
    $task = Task::factory()->create(['name' => 'Made-up mulching']);
    $a = dblEntry($person, $task, 2);
    $b = dblEntry($person, $task, 3);
    dblEntry(Person::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Once']), $task, 2);

    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01')->assertSeeText('Possible doubles: 1')
        ->assertSee('/work-hours/periods/2027-01-01/doubles', false);
    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01/doubles')
        ->assertOk()->assertSee('Madeup Twice')->assertSee('Made-up mulching')->assertSee('Keep all')->assertDontSee('Madeup Once');

    $this->actingAs($bookkeeper)->post('/work-hours/doubles/keep', ['entry_ids' => [$a->id, $b->id]])
        ->assertRedirect('/work-hours/periods/2027-01-01/doubles');

    expect($a->fresh()->double_kept_by)->toBe($bookkeeper->id)
        ->and($a->fresh()->double_kept_at)->not->toBeNull()
        ->and($b->fresh()->double_kept_by)->toBe($bookkeeper->id)
        ->and(AuditEntry::query()->where('subject_type', Entry::class)->where('subject_id', $a->id)->where('action', 'update')->exists())->toBeTrue();

    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01/doubles')->assertDontSee('Madeup Twice');
    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01')->assertSeeText('Possible doubles: 0');
});

it('takes a pair off the list once one line is withdrawn, and lists days over the maximum', function () {
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $person = Person::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Twice']);
    $task = Task::factory()->create();
    $a = dblEntry($person, $task, 2);
    dblEntry($person, $task, 2);
    $long = Person::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Long']);
    dblEntry($long, Task::factory()->create(), 10, ['work_date' => '2027-01-12']);
    dblEntry($long, Task::factory()->create(), 7, ['work_date' => '2027-01-12']);

    $this->actingAs($treasurer)->get('/work-hours/periods/2027-01-01/doubles')
        ->assertSee('Madeup Twice')->assertSee('Madeup Long')->assertSee('17 h')
        ->assertSee("/work-hours/entries/{$a->id}/withdraw", false);

    $this->actingAs($treasurer)->post("/work-hours/entries/{$a->id}/withdraw", ['reason' => 'Made-up: entered twice', 'back' => '/work-hours/periods/2027-01-01/doubles'])
        ->assertRedirect('/work-hours/periods/2027-01-01/doubles');

    $this->actingAs($treasurer)->get('/work-hours/periods/2027-01-01/doubles')->assertDontSee('Madeup Twice')->assertSee('Madeup Long');
});

it('lets the auditor look but not keep, and keeps out everyone else', function () {
    $auditor = Contact::factory()->level(AccessLevel::Auditor)->create();
    $person = Person::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Twice']);
    $task = Task::factory()->create();
    $a = dblEntry($person, $task, 2);
    dblEntry($person, $task, 2);

    $this->actingAs($auditor)->get('/work-hours/periods/2027-01-01/doubles')->assertOk()->assertSee('Madeup Twice')->assertDontSee('Keep all');
    $this->actingAs($auditor)->post('/work-hours/doubles/keep', ['entry_ids' => [$a->id]])->assertForbidden();
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create())->get('/work-hours/periods/2027-01-01/doubles')->assertForbidden();
    [$neighbour] = dblResident();
    $this->actingAs($neighbour)->post('/work-hours/doubles/keep', ['entry_ids' => [$a->id]])->assertForbidden();

    expect($a->fresh()->double_kept_by)->toBeNull();
});

it('does not take a "back" address outside the doubles pages', function () {
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $entry = dblEntry(Person::factory()->create(), Task::factory()->create(), 2);

    $this->actingAs($treasurer)->post("/work-hours/entries/{$entry->id}/withdraw", ['reason' => 'Made-up', 'back' => 'https://example.com/'])
        ->assertRedirect('/work-hours/record');
});
