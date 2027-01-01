<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Tests\Support\GroupsFixture;
use Tests\Support\RecordForm;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: Contact, 1: Contact} */
function rtResident(string $level = 'residents', array $person = []): array
{
    $user = Contact::factory()->inGroup($level)->create(['details_confirmed_at' => now()] + $person);
    $record = $user;

    return [$user, $record];
}

function rtTask(array $attributes = [], ?Contact $worker = null): Task
{
    $task = Task::factory()->approved()->create($attributes);
    if ($worker) {
        GroupsFixture::member($task->project->group, $worker, '2020-01-01');
    }

    return $task;
}

/** @return array<string, mixed> */
function rtInput(Task $task, array $overrides = []): array
{
    return array_merge(['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '2.5', 'note' => 'Made-up weeding'], $overrides);
}

it('records a neighbour\'s hours on a listed task, credited to themselves', function () {
    [$user, $person] = rtResident();
    $task = rtTask(['name' => 'Made-up weeding task'], $user);

    $this->actingAs($user)->get('/work-hours/record')->assertOk()->assertSee('Record time')->assertSee('Made-up weeding task');

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task)))->assertRedirect('/work-hours/record');

    $entry = Entry::query()->sole();
    expect($entry->entered_by)->toBe($user->id)
        ->and($entry->worker_contact_id)->toBe($person->id)
        ->and($entry->credit_contact_id)->toBe($person->id)
        ->and($entry->task_id)->toBe($task->id)
        ->and($entry->work_date->toDateString())->toBe('2027-01-15')
        ->and($entry->hours)->toBe(2.5)
        ->and($entry->note)->toBe('Made-up weeding')
        ->and(AuditEntry::query()->where('subject_type', Entry::class)->where('subject_id', $entry->id)->where('action', 'create')->exists())->toBeTrue();

    $this->get('/work-hours/record')->assertSee('Made-up weeding');
});

it('refuses a future date and a date before the recording window', function () {
    [$user] = rtResident();
    $task = rtTask();

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['work_date' => '2027-01-21'])))->assertSessionHasErrors('lines.0.work_date');
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['work_date' => '2026-06-30'])))->assertSessionHasErrors('lines.0.work_date');
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['work_date' => 'not a date'])))->assertSessionHasErrors('lines.0.work_date');

    expect(Entry::query()->count())->toBe(0);
});

it('closes the previous period once the cut-off has passed', function () {
    [$user] = rtResident();
    $task = rtTask([], $user);
    $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00'));

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['work_date' => '2026-12-31'])))->assertSessionHasErrors('lines.0.work_date');
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['work_date' => '2027-01-01'])))->assertSessionHasNoErrors();

    expect(Entry::query()->count())->toBe(1);
});

it('refuses hours of 0 or less, with more than two decimals, or above the day\'s maximum', function () {
    [$user] = rtResident();
    $task = rtTask([], $user);

    foreach (['0', '-1', '2.555', '17', 'lots', ''] as $hours) {
        $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['hours' => $hours])))->assertSessionHasErrors('lines.0.hours');
    }
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['hours' => '16'])))->assertSessionHasNoErrors();

    expect(Entry::query()->pluck('hours')->all())->toBe([16.0]);
});

it('reads the day\'s maximum from the setting', function () {
    WorkHoursRulesFixture::save(['wh.max_hours_per_day' => '8'], '2027-01-01');
    [$user] = rtResident();
    $task = rtTask([], $user);

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['hours' => '9'])))->assertSessionHasErrors('lines.0.hours');
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['hours' => '9', 'work_date' => '2026-12-30'])))->assertSessionHasNoErrors();
});

it('refuses a declined, closed, withdrawn or board task, and a task in a completed project', function () {
    [$user] = rtResident();
    $declined = Task::factory()->declined()->create();
    $closed = Task::factory()->closed()->create();
    $withdrawn = rtTask();
    $withdrawn->withdraw('Made-up: listed twice');
    $board = Task::factory()->approved()->board()->create();
    $finished = rtTask(['project_id' => Project::factory()->create(['completed_at' => now()])->id]);

    foreach ([$declined, $closed, $withdrawn, $board, $finished] as $task) {
        $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task)))->assertSessionHasErrors('task_id');
    }
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($declined, ['task_id' => 999999])))->assertSessionHasErrors('task_id');

    expect(Entry::query()->count())->toBe(0);
});

it('adds a new task while recording, and emails nobody (#462)', function () {
    [$user] = rtResident();
    $project = Project::factory()->create();
    GroupsFixture::member($project->group, $user, '2020-01-01');
    [, $convenorPerson] = rtResident();
    GroupsFixture::convenor($project->group, $convenorPerson);

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line([
        'task_id' => 'new', 'project_id' => $project->id, 'new_task_name' => 'Made-up new job',
        'work_date' => '2027-01-15', 'hours' => '3',
    ]))->assertSessionHasNoErrors();

    $task = Task::query()->where('name', 'Made-up new job')->sole();
    expect($task->project_id)->toBe($project->id)
        ->and(Entry::query()->sole()->task_id)->toBe($task->id);
    Mail::assertNothingOutgoing();
});

it('adds no task when the entry is refused', function () {
    [$user] = rtResident();
    $project = Project::factory()->create();

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line([
        'task_id' => 'new', 'project_id' => $project->id, 'new_task_name' => 'Made-up new job',
        'work_date' => '2027-01-15', 'hours' => '0',
    ]))->assertSessionHasErrors('lines.0.hours');

    expect(Task::query()->count())->toBe(0);
    Mail::assertNothingSent();
});

it('lets a resident give their hours to anyone who lived at Bend that day, in any household (#477)', function () {
    [$user, $person] = rtResident();
    $partner = rtLivesHere('Partner');
    $cared = rtLivesHere('Neighbour');
    Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Outsider']);
    $outsider = Contact::query()->where('last_name', 'Outsider')->sole();
    $task = rtTask([], $person);

    $html = $this->actingAs($user)->get('/work-hours/record')->assertSee('Who do these hours count for?')->assertSee('Madeup Partner')->assertSee('Madeup Neighbour')->assertDontSee('Madeup Outsider')->getContent();
    expect(substr_count($html, '<option value="'.$person->id.'"'))->toBe(0);

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['credit_contact_id' => $partner->id])))->assertSessionHasNoErrors();
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['credit_contact_id' => $cared->id])))->assertSessionHasNoErrors();
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['credit_contact_id' => $outsider->id])))->assertSessionHasErrors('lines.0.credit_contact_id');

    $entries = Entry::query()->orderBy('id')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries[0]->worker_contact_id)->toBe($person->id)
        ->and($entries[0]->credit_contact_id)->toBe($partner->id)
        ->and($entries[1]->credit_contact_id)->toBe($cared->id);
});

it('lets the Secretary record for another person', function () {
    $secretary = Contact::factory()->inGroup('admin-team')->create();
    $worker = rtLivesHere('Worker');
    $task = rtTask([], $worker);

    $this->actingAs($secretary)->get('/work-hours/record')->assertOk()->assertSee('Madeup Worker');
    $this->actingAs($secretary)->post('/work-hours/record', RecordForm::line(rtInput($task, ['worker_contact_id' => $worker->id])))->assertSessionHasNoErrors();

    $entry = Entry::query()->sole();
    expect($entry->worker_contact_id)->toBe($worker->id)
        ->and($entry->credit_contact_id)->toBe($worker->id)
        ->and($entry->entered_by)->toBe($secretary->id);
});

it('does not let a neighbour record for another worker, or the auditor record at all', function () {
    [$user] = rtResident();
    [$auditor] = rtResident('auditors');
    $other = Contact::factory()->create();
    $task = rtTask();

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['worker_contact_id' => $other->id])))->assertForbidden()->assertSee('You may not record hours for someone else.');
    $this->actingAs($auditor)->get('/work-hours/record')->assertForbidden();
    $this->actingAs($auditor)->post('/work-hours/record', RecordForm::line(rtInput($task)))->assertForbidden();

    expect(Entry::query()->count())->toBe(0);
});

it('lets a neighbour withdraw their own entry with a reason, and keeps it shown as withdrawn', function () {
    [$user, $person] = rtResident();
    $entry = Entry::factory()->create(['worker_contact_id' => $person->id, 'entered_by' => $user->id, 'work_date' => '2027-01-15', 'note' => 'Made-up wrong line']);

    $this->actingAs($user)->post("/work-hours/entries/{$entry->id}/withdraw", ['reason' => ' '])->assertSessionHasErrors('reason');
    expect($entry->fresh()->withdrawn_at)->toBeNull();

    $this->actingAs($user)->post("/work-hours/entries/{$entry->id}/withdraw", ['reason' => 'Made-up: wrong day'])->assertRedirect('/work-hours/record');

    $entry->refresh();
    expect($entry->withdrawn_at)->not->toBeNull()
        ->and($entry->withdrawn_by)->toBe($user->id)
        ->and($entry->withdrawal_reason)->toBe('Made-up: wrong day')
        ->and(Entry::query()->count())->toBe(1);

    $this->get('/work-hours/record')->assertSee('Made-up wrong line')->assertSee('Withdrawn')->assertSee('Made-up: wrong day');
});

it('does not let a neighbour withdraw another\'s entry, a paper-sheet entry or one outside the window', function () {
    [$user, $person] = rtResident();
    $others = Entry::factory()->create(['work_date' => '2027-01-15']);
    $paper = Entry::factory()->create(['worker_contact_id' => $person->id, 'work_date' => '2027-01-15', 'paper_sheet_id' => PaperSheet::factory()->create()->id]);
    $old = Entry::factory()->create(['worker_contact_id' => $person->id, 'entered_by' => $user->id, 'work_date' => '2026-06-20']);

    foreach ([$others, $paper, $old] as $entry) {
        $this->actingAs($user)->post("/work-hours/entries/{$entry->id}/withdraw", ['reason' => 'Made-up reason'])->assertForbidden();
        expect($entry->fresh()->withdrawn_at)->toBeNull();
    }
});

it('lets the Treasurer withdraw any entry at any time', function () {
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $old = Entry::factory()->create(['work_date' => '2026-03-10', 'paper_sheet_id' => PaperSheet::factory()->create()->id]);

    $this->actingAs($treasurer)->post("/work-hours/entries/{$old->id}/withdraw", ['reason' => 'Made-up: entered twice'])->assertRedirect();

    expect($old->fresh()->withdrawn_at)->not->toBeNull();
});

it('puts 31 December and 1 January entries in their own periods', function () {
    [$user] = rtResident();
    $task = rtTask([], $user);

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['work_date' => '2026-12-31'])))->assertSessionHasNoErrors();
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task, ['work_date' => '2027-01-01'])))->assertSessionHasNoErrors();

    $calendar = app(PeriodCalendar::class);
    $periods = Entry::query()->orderBy('work_date')->get()->map(fn (Entry $entry) => $calendar->containing(CarbonImmutable::parse($entry->work_date))->key())->all();
    expect($periods)->toBe(['2026-07-01', '2027-01-01']);
});

it('strikes a withdrawn entry through on the record page', function () {
    [$user, $person] = rtResident();
    $entry = Entry::factory()->create(['worker_contact_id' => $person->id, 'entered_by' => $user->id, 'work_date' => '2027-01-15', 'note' => 'Made-up struck line']);
    $entry->withdraw('Made-up: wrong day');

    expect($this->actingAs($user)->get('/work-hours/record')->getContent())
        ->toMatch('/<td class="line-through">(?:(?!<\/td>).)*Made-up struck line/s');
});

it('checks who may withdraw each of 20 entries without reading the settings for every row', function () {
    [$user, $person] = rtResident();
    $task = rtTask();
    $this->actingAs($user);
    $measure = function (int $rows) use ($user, $person, $task): int {
        while (Entry::query()->count() < $rows) {
            Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'entered_by' => $user->id, 'work_date' => sprintf('2027-01-%02d', Entry::query()->count() + 1)]);
        }
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $content = $this->get('/work-hours/record')->assertOk()->getContent();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect(substr_count($content, '/withdraw"'))->toBe($rows);

        return $queries;
    };

    $two = $measure(2);
    $twenty = $measure(20);

    // The page reads the settings for today's period once; each row adds nothing.
    expect($twenty)->toBeLessThanOrEqual($two)->and($twenty)->toBeLessThan(90);
});

it('goes back only to a known page: a trailing newline or another host falls back to the record page', function (string $back) {
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $entry = Entry::factory()->create(['worker_contact_id' => Contact::factory()->withoutLogin()->create()->id, 'work_date' => '2027-01-15']);
    // Input is normally trimmed before it gets here; the check must hold without that.
    $this->withoutMiddleware(TrimStrings::class);

    $this->actingAs($treasurer)->post("/work-hours/entries/{$entry->id}/withdraw", ['reason' => 'Made-up', 'back' => $back])
        ->assertRedirect('/work-hours/record');
})->with([
    'trailing newline' => ["/work-hours/paper/1\n"],
    'another host' => ['//evil.example/work-hours/paper/1'],
]);

it('checks doubles and the day\'s maximum after locking the worker, inside the saving transaction (#203)', function () {
    [$user, $person] = rtResident();
    $task = rtTask([], $user);

    // A second submit waits on the lock on the worker's row, then sees the first line in its checks.
    $log = [];
    DB::listen(function ($query) use (&$log) {
        $sql = strtolower($query->sql);
        $log[] = match (true) {
            str_contains($sql, 'for update') && str_contains($sql, '`contacts`') => 'lock',
            str_contains($sql, 'select') && str_contains($sql, '`wh_entries`') && ! str_contains($sql, 'for update') => 'check',
            str_starts_with($sql, 'insert into `wh_entries`') => 'insert',
            default => 'other',
        };
    });

    app(RecordEntry::class)->handle($user, rtInput($task, ['hours' => '10']));

    $log = array_values(array_filter($log, fn ($kind) => $kind !== 'other'));
    $lock = array_search('lock', $log, true);
    $insert = array_search('insert', $log, true);
    expect($lock)->not->toBeFalse()
        ->and($insert)->toBeGreaterThan($lock)
        ->and(array_slice($log, $lock + 1, $insert - $lock - 1))->toContain('check');

    // The checks inside see a line saved meanwhile: the same line again is refused above the day's maximum.
    expect(fn () => app(RecordEntry::class)->handle($user, rtInput($task, ['hours' => '10'])))->toThrow(ValidationException::class);
    expect(Entry::query()->count())->toBe(1);
});

it('refuses the second of two identical submits, and its form is sent only once (#203)', function () {
    [$user] = rtResident();
    $task = rtTask([], $user);

    $this->actingAs($user)->get('/work-hours/record')->assertOk()->assertSee('action="/work-hours/record" data-submit-once', false);

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task)))->assertRedirect('/work-hours/record');
    $this->actingAs($user)->post('/work-hours/record', RecordForm::line(rtInput($task)))->assertSessionHasErrors('lines.0.doubles');

    expect(Entry::query()->count())->toBe(1);
});

it('reads the periods and the policy version once when recording one line (#208)', function () {
    [$user] = rtResident();
    $task = rtTask([], $user);
    // The periods are minted once, on their first day; this measures an ordinary day after that.
    $calendar = app(PeriodCalendar::class);
    $calendar->previous($calendar->containing('2027-01-15'));
    app()->forgetScopedInstances();

    $log = [];
    DB::listen(function ($query) use (&$log) {
        $sql = strtolower($query->sql);
        if (str_starts_with($sql, 'select') && (str_contains($sql, 'from `wh_periods`') || str_contains($sql, 'from `policy_versions`'))) {
            $log[] = $sql;
        }
    });

    app(RecordEntry::class)->handle($user, rtInput($task, ['count_in_period' => '2027-01-01']));

    // The period worked in, the one before (a choice for carrying hours) and the version they run under, each read once.
    expect(count($log))->toBeLessThanOrEqual(3);
});

it('asks why an entry is withdrawn in a pop-up behind a Withdraw button, and reopens it when refused', function () {
    [$user, $person] = rtResident();
    $entry = Entry::factory()->create(['worker_contact_id' => $person->id, 'entered_by' => $user->id, 'work_date' => '2027-01-15']);
    $id = "withdraw-entry-{$entry->id}";

    $html = $this->actingAs($user)->get('/work-hours/record')->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"{$id}\"")
        ->and(Str::before($html, "<dialog id=\"{$id}\""))->not->toContain('name="reason"')
        ->and(Str::between($html, "<dialog id=\"{$id}\"", '</dialog>'))->toContain('name="reason"');

    $this->followingRedirects()->from('/work-hours/record')->post("/work-hours/entries/{$entry->id}/withdraw", ['reason' => ' ', 'dialog' => $id])
        ->assertOk()->assertSee("<dialog id=\"{$id}\" data-open-on-load", false);
});

it('takes a new task picked under its project in the task steps, as "new:<project>" (#417)', function () {
    [$user] = rtResident();
    $project = Project::factory()->create();
    GroupsFixture::member($project->group, $user, '2020-01-01');

    $this->actingAs($user)->post('/work-hours/record', RecordForm::line([
        'task_id' => 'new:'.$project->id, 'project_id' => '', 'new_task_name' => 'Made-up new job',
        'work_date' => '2027-01-15', 'hours' => '3',
    ]))->assertSessionHasNoErrors();

    expect(Task::query()->where('name', 'Made-up new job')->sole()->project_id)->toBe($project->id);
});

it('offers a new task under every project in the task steps, and comes back to it after a refused save (#417)', function () {
    [$user] = rtResident();
    $project = Project::factory()->create(['name' => 'Made-up empty project']);
    GroupsFixture::member($project->group, $user, '2020-01-01');
    $this->actingAs($user);

    $html = $this->get('/work-hours/record')->assertOk()->getContent();
    expect($html)->toContain('data-picker="Group|Team|Project|Task"')
        ->and($html)->toContain('&quot;value&quot;:&quot;new:'.$project->id.'&quot;')
        // The project is picked in the task steps, so its own field is only for a page without the script.
        ->and($html)->toContain('data-hidden-with-picker="task_id"')
        ->and($html)->toContain('data-reveal-for="task_id"');

    $this->followingRedirects()->from('/work-hours/record')->post('/work-hours/record', RecordForm::line([
        'task_id' => 'new:'.$project->id, 'new_task_name' => '', 'work_date' => '2027-01-15', 'hours' => '3',
    ]))->assertOk()->assertSee('data-picker-value="new:'.$project->id.'"', false);
});

/** A person with a home at Bend from $in, and up to $out when given (#417). */
function rtLivesHere(string $name, string $in = '2020-01-01', ?string $out = null, string $role = 'owner'): Contact
{
    $person = Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => $name]);
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => $role, 'moved_in' => $in, 'moved_out' => $out]);

    return $person;
}

it('offers the hours only to people who lived at Bend on the work date, as the date changes (#417)', function () {
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    rtLivesHere('Stayer');
    rtLivesHere('Leaver', '2020-01-01', '2026-12-01');
    rtLivesHere('Newcomer', '2027-01-10');
    rtLivesHere('Visitor', '2026-01-01', null, 'visitor');
    Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Outsider']);
    // An owner who lives elsewhere still owes hours for their lot, so the hours may count for them.
    $owner = Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Owner']);
    LotOwner::factory()->create(['contact_id' => $owner->id, 'owned_from' => '2020-01-01']);
    $this->actingAs($treasurer);

    // The form opens on today's date, 20 January 2027; the date field reloads the list.
    $html = $this->get('/work-hours/record')->assertOk()->getContent();
    preg_match('/<select name="lines\[0\]\[credit_contact_id\]".*?<\/select>/s', $html, $list);
    expect($html)->toContain('hx-get="/work-hours/record/people"')
        ->and($list[0])->toContain('Madeup Newcomer')->toContain('Madeup Owner')->toContain('Madeup Stayer')
        ->not->toContain('Madeup Leaver')->not->toContain('Madeup Visitor')->not->toContain('Madeup Outsider');

    // A date back in November: the leaver still lived here, the newcomer not yet.
    $this->get('/work-hours/record/people?lines[3][work_date]=2026-11-15')->assertOk()
        ->assertSee('Madeup Leaver')->assertSee('Madeup Stayer')
        ->assertDontSee('Madeup Newcomer')->assertDontSee('Madeup Outsider')->assertDontSee('Madeup Visitor');
});

it('refuses hours counted for someone who did not live at Bend on the work date (#417)', function () {
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $leaver = rtLivesHere('Leaver', '2020-01-01', '2026-12-01');
    $worker = rtLivesHere('Worker');
    $task = rtTask([], $worker);

    $this->actingAs($treasurer)->post('/work-hours/record', RecordForm::line(rtInput($task, ['worker_contact_id' => $worker->id, 'credit_contact_id' => $leaver->id])))
        ->assertSessionHasErrors(['lines.0.credit_contact_id' => 'These hours can count only for someone who lived at Bend or owned a lot there on that day.']);
    $this->actingAs($treasurer)->post('/work-hours/record', RecordForm::line(rtInput($task, ['worker_contact_id' => $worker->id, 'credit_contact_id' => $leaver->id, 'work_date' => '2026-11-15'])))
        ->assertSessionHasNoErrors();

    expect(Entry::query()->sole()->credit_contact_id)->toBe($leaver->id);
});

it('shows a resident today\'s people for a date that takes no hours, and not who lived at Bend back then (#477)', function (string $date) {
    [$user] = rtResident();
    rtLivesHere('Stayer');
    rtLivesHere('Longgone', '2015-01-01', '2018-01-01');
    rtLivesHere('Comingsoon', '2028-01-01');
    $this->actingAs($user);

    $this->get("/work-hours/record/people?lines[0][work_date]={$date}")->assertOk()
        ->assertSee('Madeup Stayer')->assertDontSee('Madeup Longgone')->assertDontSee('Madeup Comingsoon');
    $this->withSession(['_old_input' => ['lines' => [['work_date' => $date]]]])->get('/work-hours/record')->assertOk()
        ->assertSee('Madeup Stayer')->assertDontSee('Madeup Longgone')->assertDontSee('Madeup Comingsoon');
})->with(['2016-06-01', '2028-06-01']);

it('offers a resident only the people who lived at Bend on the work date (#417)', function () {
    [$user, $person] = rtResident();
    $household = Household::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id]);
    $partner = Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Partner']);
    Occupancy::factory()->create(['contact_id' => $partner->id, 'household_id' => $household->id, 'role' => 'family', 'moved_in' => '2027-01-10']);
    $task = rtTask([], $person);
    $this->actingAs($user);

    $this->get('/work-hours/record/people?lines[3][work_date]=2027-01-15')->assertOk()->assertSee('Madeup Partner');
    $this->get('/work-hours/record/people?lines[3][work_date]=2027-01-05')->assertOk()->assertDontSee('Madeup Partner');
    $this->post('/work-hours/record', RecordForm::line(rtInput($task, ['work_date' => '2027-01-05', 'credit_contact_id' => $partner->id])))
        ->assertSessionHasErrors('lines.0.credit_contact_id');
});

it('offers as the worker only people who lived at Bend or owned a lot there on the work date, and refuses anyone else (#417)', function () {
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $leaver = rtLivesHere('Leaver', '2020-01-01', '2026-12-01');
    $stayer = rtLivesHere('Stayer');
    Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Outsider']);
    $task = rtTask([], $leaver);
    $this->actingAs($treasurer);

    $html = $this->get('/work-hours/record')->assertOk()->getContent();
    preg_match('/<select name="lines\[0\]\[worker_contact_id\]".*?<\/select>/s', $html, $workers);
    expect($html)->toContain('hx-include="#line-0-people select"')
        ->and($workers[0])->toContain('Madeup Stayer')->not->toContain('Madeup Leaver')->not->toContain('Madeup Outsider');
    $this->get('/work-hours/record/people?lines[3][work_date]=2026-11-15&lines[3][worker_contact_id]='.$leaver->id)->assertOk()
        ->assertSee('<option value="'.$leaver->id.'" selected', false)->assertDontSee('Madeup Outsider');

    $this->post('/work-hours/record', RecordForm::line(rtInput($task, ['worker_contact_id' => $leaver->id])))
        ->assertSessionHasErrors(['lines.0.worker_contact_id' => 'Pick someone who lived at Bend or owned a lot there on that day.']);
    $this->post('/work-hours/record', RecordForm::line(rtInput($task, ['worker_contact_id' => $leaver->id, 'work_date' => '2026-11-15'])))->assertSessionHasNoErrors();
    expect(Entry::query()->sole()->worker_contact_id)->toBe($leaver->id)
        ->and($stayer->id)->toBeInt();
});

it('offers the Record time link only to someone who may record, on My hours and on Task lists (#417)', function (string $group, bool $offered) {
    $this->actingAs(Contact::factory()->inGroup($group)->create());

    foreach (['/work-hours', '/work-hours/tasks'] as $page) {
        $html = $this->get($page)->assertOk()->getContent();
        expect(str_contains($html, 'href="/work-hours/record"'))->toBe($offered, "{$page} for {$group}");
    }
})->with([['residents', true], ['bookkeepers', true], ['auditors', false]]);
