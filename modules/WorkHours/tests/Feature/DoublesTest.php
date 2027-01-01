<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Entries\DoubleCheck;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\RecordForm;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: Contact, 1: Contact} */
function dblResident(string $level = 'residents'): array
{
    $user = Contact::factory()->inGroup($level)->create(['first_name' => 'Madeup', 'last_name' => 'Doubler']);
    $person = $user;

    return [$user, $person];
}

function dblEntry(Contact $worker, Task $task, float $hours, array $attributes = []): Entry
{
    return Entry::factory()->create(array_merge([
        'worker_contact_id' => $worker->id, 'credit_contact_id' => $worker->id, 'task_id' => $task->id,
        'work_date' => '2027-01-15', 'hours' => $hours,
    ], $attributes));
}

/** @return list<string> */
function dblReasons(Contact $worker, Task $task, float $hours, ?Contact $credit = null, ?Contact $by = null): array
{
    return app(DoubleCheck::class)->reasons($by ?? $worker, $worker->id, ($credit ?? $worker)->id, CarbonImmutable::parse('2027-01-15'), $task->id, $hours);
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
    $partner = Contact::factory()->create();
    $task = Task::factory()->create();
    dblEntry($partner, $task, 2, ['credit_contact_id' => $person->id]);

    expect(dblReasons($person, $task, 2))->toBe(['Someone else already recorded 2 h on the same task and day for this person (online).']);
});

it('tells whoever gives hours to a neighbour that they may be recorded already, without the hours or where from (#477)', function () {
    [, $giver] = dblResident();
    $neighbour = Contact::factory()->create();
    $task = Task::factory()->create();
    $sheet = PaperSheet::factory()->create(['ref' => 'P-2027-009']);
    dblEntry($neighbour, $task, 3.25, ['paper_sheet_id' => $sheet->id]);
    dblEntry($neighbour, $task, 1.75);
    $neutral = ['Hours on the same task and day may already be recorded for this person.'];

    expect(dblReasons($giver, $task, 2, $neighbour))->toBe($neutral);

    GroupsFixture::member($task->project->group, $giver, '2020-01-01');
    Occupancy::factory()->create(['contact_id' => $neighbour->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $this->actingAs($giver)->post('/work-hours/record', RecordForm::line(['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '2', 'credit_contact_id' => $neighbour->id]))
        ->assertSessionHasErrors(['lines.0.doubles' => $neutral[0]]);
});

it('shows the hours already recorded to a housemate, a carer and whoever records for others (#477)', function (string $who) {
    [, $giver] = dblResident($who === 'officer' ? 'finance-team' : 'residents');
    $person = $who === 'carer' ? Contact::factory()->caredForBy($giver)->create() : Contact::factory()->create();
    if ($who === 'housemate') {
        $household = Household::factory()->create();
        foreach ([$giver, $person] as $one) {
            Occupancy::factory()->create(['contact_id' => $one->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
        }
    }
    $task = Task::factory()->create();
    dblEntry($person, $task, 3.25);

    expect(dblReasons($giver, $task, 2, $person))->toBe(['Someone else already recorded 3.25 h on the same task and day for this person (online).']);
})->with(['housemate', 'carer', 'officer']);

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
    GroupsFixture::member($task->project->group, $person, '2020-01-01');
    $input = ['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '2', 'note' => 'Made-up second go'];

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line($input))->assertSessionHasErrors('lines.0.doubles');
    expect(Entry::query()->count())->toBe(1);

    $this->actingAs($user)->from('/work-hours/record')->followingRedirects()->post('/work-hours/record', RecordForm::line($input))
        ->assertSee('This exact line, 2 h on the same task and day, is already recorded (online).')
        ->assertSee('This is not a double')
        ->assertSee('Made-up second go');

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line($input + ['not_a_double' => '1']))->assertSessionHasNoErrors();

    $entry = Entry::query()->latest('id')->first();
    expect(Entry::query()->count())->toBe(2)
        ->and($entry->double_confirmed_by)->toBe($user->id)
        ->and(Entry::query()->oldest('id')->first()->double_confirmed_by)->toBeNull();
});

it('refuses a day total above the maximum even with the tick', function () {
    [$user, $person] = dblResident();
    dblEntry($person, Task::factory()->create(), 10);
    $task = Task::factory()->create();
    GroupsFixture::member($task->project->group, $person, '2020-01-01');
    $input = ['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '7', 'not_a_double' => '1'];

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line($input))->assertSessionHasErrors(['lines.0.hours', 'lines.0.doubles']);
    $this->actingAs($user)->from('/work-hours/record')->followingRedirects()->post('/work-hours/record', RecordForm::line($input))
        ->assertSee('With this line, 17 h would be recorded for this day, more than the 16 h allowed for one day.')
        ->assertDontSee('This is not a double');

    expect(Entry::query()->count())->toBe(1);
});

it('lists a pair on the doubles page, and "accept all" takes it off the list', function () {
    $bookkeeper = Contact::factory()->inGroup('bookkeepers')->create();
    $person = Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Twice']);
    $task = Task::factory()->create(['name' => 'Made-up mulching']);
    $a = dblEntry($person, $task, 2);
    $b = dblEntry($person, $task, 3);
    dblEntry(Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Once']), $task, 2);

    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01')->assertSeeText('Possible doubles 1')
        ->assertSee('/work-hours/periods/2027-01-01/doubles', false);
    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01/doubles')
        ->assertOk()->assertSee('Madeup Twice')->assertSee('Made-up mulching')->assertSee('Accept all')->assertDontSee('Madeup Once');

    $this->actingAs($bookkeeper)->post('/work-hours/doubles/keep', ['entry_ids' => [$a->id, $b->id]])
        ->assertRedirect('/work-hours/periods/2027-01-01/doubles');

    expect($a->fresh()->double_kept_by)->toBe($bookkeeper->id)
        ->and($a->fresh()->double_kept_at)->not->toBeNull()
        ->and($b->fresh()->double_kept_by)->toBe($bookkeeper->id)
        ->and(AuditEntry::query()->where('subject_type', Entry::class)->where('subject_id', $a->id)->where('action', 'update')->exists())->toBeTrue();

    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01/doubles')->assertDontSee('Madeup Twice');
    $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01')->assertSeeText('Possible doubles 0');
});

it('takes a pair off the list once one line is withdrawn, and lists days over the maximum', function () {
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Madeup', 'last_name' => 'Twice']);
    $task = Task::factory()->create();
    $a = dblEntry($person, $task, 2);
    dblEntry($person, $task, 2);
    $long = Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Long']);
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
    $auditor = Contact::factory()->inGroup('auditors')->create();
    $person = Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Twice']);
    $task = Task::factory()->create();
    $a = dblEntry($person, $task, 2);
    dblEntry($person, $task, 2);

    $this->actingAs($auditor)->get('/work-hours/periods/2027-01-01/doubles')->assertOk()->assertSee('Madeup Twice')->assertDontSee('Accept all');
    $this->actingAs($auditor)->post('/work-hours/doubles/keep', ['entry_ids' => [$a->id]])->assertForbidden();
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get('/work-hours/periods/2027-01-01/doubles')->assertOk();
    [$neighbour] = dblResident();
    $this->actingAs($neighbour)->post('/work-hours/doubles/keep', ['entry_ids' => [$a->id]])->assertForbidden();

    expect($a->fresh()->double_kept_by)->toBeNull();
});

it('does not take a "back" address outside the doubles pages', function () {
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $entry = dblEntry(Contact::factory()->withoutLogin()->create(), Task::factory()->create(), 2);

    $this->actingAs($treasurer)->post("/work-hours/entries/{$entry->id}/withdraw", ['reason' => 'Made-up', 'back' => 'https://example.com/'])
        ->assertRedirect('/work-hours/record');
});

it('asks why a double is withdrawn in a pop-up behind a Withdraw button, and reopens it when refused', function () {
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Madeup', 'last_name' => 'Twice']);
    $task = Task::factory()->create();
    $a = dblEntry($person, $task, 2);
    dblEntry($person, $task, 2);
    $id = "withdraw-entry-{$a->id}";
    $page = '/work-hours/periods/2027-01-01/doubles';

    $html = $this->actingAs($treasurer)->get($page)->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"{$id}\"")
        ->and((string) preg_replace('#<dialog.*?</dialog>#s', '', $html))->not->toContain('name="reason"')
        ->and(Str::between($html, "<dialog id=\"{$id}\"", '</dialog>'))->toContain('name="reason"');

    $this->followingRedirects()->from($page)->post("/work-hours/entries/{$a->id}/withdraw", ['reason' => ' ', 'back' => $page, 'dialog' => $id])
        ->assertOk()->assertSee("<dialog id=\"{$id}\" data-open-on-load", false);
});
