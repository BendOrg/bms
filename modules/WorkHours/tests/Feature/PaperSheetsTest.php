<?php

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\PolicyFixture;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    Storage::fake('public');
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: Contact, 1: Contact} */
function psNeighbour(): array
{
    $user = Contact::factory()->inGroup('residents')->create();
    $record = $user;
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    Occupancy::factory()->create(['contact_id' => $record->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    return [$user, $record];
}

function psStaff(string $level = 'finance-team'): Contact
{
    return Contact::factory()->inGroup($level)->create();
}

/** @return array<string, mixed> */
function psSheet(Contact $person, array $over = []): array
{
    return $over + ['contact_id' => $person->id, 'received_date' => '2027-01-15', 'hours_on_sheet' => '5'];
}

function psLogged(Contact $by, Contact $person, array $over = []): PaperSheet
{
    test()->actingAs($by)->post('/work-hours/paper', psSheet($person, $over))->assertSessionHasNoErrors();

    return PaperSheet::query()->latest('id')->firstOrFail();
}

it('numbers sheets by the year they were handed in, starting again each year', function () {
    [, $person] = psNeighbour();
    $treasurer = psStaff();
    // Each logged within the 7 days wh.paper_sheet_log_days allows.
    $this->travelTo(CarbonImmutable::parse('2027-03-02 10:00'));
    expect(psLogged($treasurer, $person, ['received_date' => '2027-03-01'])->ref)->toBe('P-2027-001');
    $this->travelTo(CarbonImmutable::parse('2027-04-02 10:00'));
    expect(psLogged($treasurer, $person, ['received_date' => '2027-04-01'])->ref)->toBe('P-2027-002');
    $this->travelTo(CarbonImmutable::parse('2028-01-06 10:00'));
    expect(psLogged($treasurer, $person, ['received_date' => '2028-01-05'])->ref)->toBe('P-2028-001')
        ->and(psLogged($treasurer, $person, ['received_date' => '2027-12-31'])->ref)->toBe('P-2027-003');

    $sheet = PaperSheet::query()->where('ref', 'P-2027-001')->sole();
    expect($sheet->contact_id)->toBe($person->id)
        ->and($sheet->received_by)->toBe($treasurer->id)
        ->and($sheet->hours_on_sheet)->toBe(5.0)
        ->and($sheet->status)->toBe('to_enter')
        ->and(AuditEntry::query()->where('subject_type', PaperSheet::class)->where('subject_id', $sheet->id)->where('action', 'create')->exists())->toBeTrue();
});

it('tries once more when another save took the same number at the same moment (#210)', function () {
    [, $person] = psNeighbour();
    $raced = false;
    // Stands in for a second save that took the number between the read and the insert.
    PaperSheet::creating(function (PaperSheet $sheet) use (&$raced, $person) {
        if (! $raced) {
            $raced = true;
            PaperSheet::factory()->create(['ref' => $sheet->ref, 'contact_id' => $person->id]);
        }
    });

    $sheet = psLogged(psStaff(), $person);

    expect($raced)->toBeTrue()
        ->and($sheet->ref)->toBe('P-2027-001')
        ->and(PaperSheet::query()->count())->toBe(1);
});

it('refuses a sheet without a person, with a future date or without the total', function (array $over, string $field) {
    [, $person] = psNeighbour();

    $this->actingAs(psStaff())->post('/work-hours/paper', psSheet($person, $over))->assertSessionHasErrors($field);
    expect(PaperSheet::query()->count())->toBe(0);
})->with([
    'no person' => [['contact_id' => ''], 'contact_id'],
    'future date' => [['received_date' => '2027-01-21'], 'received_date'],
    'no total' => [['hours_on_sheet' => ''], 'hours_on_sheet'],
    'negative total' => [['hours_on_sheet' => '-1'], 'hours_on_sheet'],
]);

it('logs a sheet handed in as many days ago as wh.paper_sheet_log_days allows, and refuses one older (#202)', function () {
    [, $person] = psNeighbour();
    $treasurer = psStaff();

    // Today is 20 January 2027 and the fixture allows 7 days.
    expect(psLogged($treasurer, $person, ['received_date' => '2027-01-13'])->received_date->toDateString())->toBe('2027-01-13');

    $this->actingAs($treasurer)->post('/work-hours/paper', psSheet($person, ['received_date' => '2027-01-12']))
        ->assertSessionHasErrors(['received_date' => 'A sheet must be logged within 7 days of the day it was handed in, as the Work Contributions Policy sets. This one was handed in 8 days ago.']);
    expect(PaperSheet::query()->count())->toBe(1);
});

it('reads the limit in force on the day of logging (#202)', function () {
    [, $person] = psNeighbour();
    WorkHoursRulesFixture::save(['wh.paper_sheet_log_days' => '14'], '2027-01-01');

    psLogged(psStaff(), $person, ['received_date' => '2027-01-06']);
    expect(PaperSheet::query()->count())->toBe(1);
});

it('stops with a message naming the setting when the limit is missing or blank (#202)', function (?string $value) {
    [, $person] = psNeighbour();
    if ($value === null) {
        $values = PolicyVersion::inForce(app(PolicyRegistry::class)->row('work-contributions'), '2027-01-01')->values();
        unset($values['wh.paper_sheet_log_days']);
        PolicyFixture::accept('work-contributions', $values, '2027-01-01');
    } else {
        WorkHoursRulesFixture::save(['wh.paper_sheet_log_days' => $value], '2027-01-01');
    }

    $this->actingAs(psStaff())->post('/work-hours/paper', psSheet($person))
        ->assertStatus(503)->assertSee('wh.paper_sheet_log_days')->assertSee('in force on 2027-01-20');
    expect(PaperSheet::query()->count())->toBe(0);
})->with(['missing' => [null], 'blank' => ['']]);

it('lets the Treasurer, Bookkeeper and Secretary log sheets, and nobody else', function () {
    [$neighbour, $person] = psNeighbour();

    foreach (['finance-team', 'bookkeepers', 'admin-team'] as $level) {
        $this->actingAs(psStaff($level))->get('/work-hours/paper')->assertOk()->assertSee('Paper sheets');
    }
    $this->actingAs($neighbour)->get('/work-hours/paper')->assertForbidden();
    $this->actingAs($neighbour)->post('/work-hours/paper', psSheet($person))->assertForbidden();
    $this->actingAs(psStaff('auditors'))->get('/work-hours/paper')->assertForbidden();
    $this->actingAs(psStaff('auditors'))->post('/work-hours/paper', psSheet($person))->assertForbidden();

    $sheet = PaperSheet::factory()->create(['contact_id' => $person->id]);
    $this->actingAs($neighbour)->get('/work-hours/paper/'.$sheet->id)->assertForbidden();
    $this->actingAs($neighbour)->post('/work-hours/paper/'.$sheet->id.'/check', ['difference_reason' => 'x'])->assertForbidden();
    expect(PaperSheet::query()->count())->toBe(1);
});

it('enters a line as the sheet\'s person, dated within the window of the day it was handed in', function () {
    [, $person] = psNeighbour();
    $treasurer = psStaff();
    $task = Task::factory()->approved()->create(['name' => 'Made-up fence mending']);
    GroupsFixture::member($task->project->group, $person, '2020-01-01');
    $sheet = psLogged($treasurer, $person, ['received_date' => '2027-01-15']);

    // Past the cut-off for the period ending 31 December 2026, which online entries can no longer reach.
    $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00'));

    $this->actingAs($treasurer)->get('/work-hours/paper/'.$sheet->id)->assertOk()->assertSee('P-2027-001')->assertSee('Made-up fence mending');
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2026-12-20', 'hours' => '3', 'note' => 'Made-up line'])
        ->assertRedirect('/work-hours/paper/'.$sheet->id)->assertSessionHasNoErrors();

    $entry = Entry::query()->sole();
    expect($entry->paper_sheet_id)->toBe($sheet->id)
        ->and($entry->worker_contact_id)->toBe($person->id)
        ->and($entry->credit_contact_id)->toBe($person->id)
        ->and($entry->entered_by)->toBe($treasurer->id)
        ->and($entry->work_date->toDateString())->toBe('2026-12-20')
        ->and($entry->source())->toBe('paper sheet P-2027-001');

    // Before the window of the day it was handed in, and after the day it was handed in.
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2026-06-30', 'hours' => '1'])->assertSessionHasErrors('work_date');
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-16', 'hours' => '1'])->assertSessionHasErrors('work_date');
    // The sheet's person is the worker, whatever the form says.
    [, $other] = psNeighbour();
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-05', 'hours' => '1', 'worker_contact_id' => $other->id])->assertSessionHasNoErrors();
    expect(Entry::query()->latest('id')->first()->worker_contact_id)->toBe($person->id)
        ->and(Entry::query()->count())->toBe(2);
});

it('does not let a neighbour withdraw a line entered from their paper sheet', function () {
    [$neighbour, $person] = psNeighbour();
    $treasurer = psStaff();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $person, '2020-01-01');
    $sheet = psLogged($treasurer, $person);
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-08', 'hours' => '2'])->assertSessionHasNoErrors();
    $entry = Entry::query()->sole();
    // The sheet's page names the worker in each line's Withdraw pop-up, so it loads them (#385). Lazy loading only
    // fails among several models, so a second line is entered first.
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-09', 'hours' => '1'])->assertSessionHasNoErrors();
    $this->actingAs($treasurer)->get('/work-hours/paper/'.$sheet->id)->assertOk()
        ->assertSee('data-dialog-open="withdraw-entry-'.$entry->id.'"', false);

    $this->actingAs($neighbour)->post('/work-hours/entries/'.$entry->id.'/withdraw', ['reason' => 'Made-up'])->assertForbidden();
    $this->actingAs($treasurer)->post('/work-hours/entries/'.$entry->id.'/withdraw', ['reason' => 'Made-up typo', 'back' => '/work-hours/paper/'.$sheet->id])
        ->assertRedirect('/work-hours/paper/'.$sheet->id);
    expect($entry->fresh()->withdrawn_at)->not->toBeNull();
});

it('checks the total: the same total marks it entered, a different one needs a reason', function () {
    [, $person] = psNeighbour();
    $treasurer = psStaff();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $person, '2020-01-01');
    $sheet = psLogged($treasurer, $person, ['hours_on_sheet' => '5']);
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-08', 'hours' => '3'])->assertSessionHasNoErrors();

    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/check', ['difference_reason' => ''])->assertSessionHasErrors('difference_reason');
    expect($sheet->fresh()->status)->toBe('to_enter');

    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/check', ['difference_reason' => 'Made-up: one line was added up twice on the sheet'])
        ->assertRedirect('/work-hours/paper/'.$sheet->id);
    $sheet->refresh();
    expect($sheet->status)->toBe('entered')
        ->and($sheet->checked_by)->toBe($treasurer->id)
        ->and($sheet->checked_at)->not->toBeNull()
        ->and($sheet->difference_reason)->toBe('Made-up: one line was added up twice on the sheet');

    // A checked sheet takes no new lines and is not checked again.
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-09', 'hours' => '2'])->assertSessionHasErrors('paper_sheet_id');
    expect(Entry::query()->count())->toBe(1);

    $same = psLogged($treasurer, $person, ['hours_on_sheet' => '2.5']);
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$same->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-02', 'hours' => '2.5'])->assertSessionHasNoErrors();
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$same->id.'/check', [])->assertSessionHasNoErrors();
    expect($same->fresh()->status)->toBe('entered')->and($same->fresh()->difference_reason)->toBeNull();
});

it('shows the neighbour which paper sheet a line came from', function () {
    [$neighbour, $person] = psNeighbour();
    $treasurer = psStaff();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $person, '2020-01-01');
    $sheet = psLogged($treasurer, $person);
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-08', 'hours' => '2'])->assertSessionHasNoErrors();

    $this->actingAs($neighbour)->get('/work-hours')->assertOk()->assertSee('from paper sheet P-2027-001');
});

it('keeps the scan on the private disk and serves it only to those who manage sheets', function () {
    [$neighbour, $person] = psNeighbour();
    $treasurer = psStaff();

    $sheet = psLogged($treasurer, $person, ['scan' => UploadedFile::fake()->image('Jane Citizen sheet.png', 400, 600)]);

    expect($sheet->scan_path)->not->toBeNull()
        ->and($sheet->scan_path)->not->toContain('Jane')
        ->and(Storage::disk('local')->exists($sheet->scan_path))->toBeTrue()
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(file_exists(public_path($sheet->scan_path)))->toBeFalse();

    $this->actingAs($neighbour)->get('/work-hours/files/paper-sheet/'.$sheet->id)->assertForbidden();
    $this->actingAs(psStaff('auditors'))->get('/work-hours/files/paper-sheet/'.$sheet->id)->assertForbidden();

    $response = $this->actingAs($treasurer)->get('/work-hours/files/paper-sheet/'.$sheet->id);
    $response->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Content-Disposition'))->toBe('inline')
        ->and($response->streamedContent())->toBe(Storage::disk('local')->get($sheet->scan_path));

    $this->actingAs($treasurer)->get('/work-hours/files/something-else/'.$sheet->id)->assertNotFound();
    $this->actingAs($treasurer)->get('/work-hours/files/paper-sheet/999999')->assertNotFound();
    $without = psLogged($treasurer, $person);
    $this->actingAs($treasurer)->get('/work-hours/files/paper-sheet/'.$without->id)->assertNotFound();
});

it('takes images up to 5 MB only as scans', function (UploadedFile $file) {
    [, $person] = psNeighbour();

    $this->actingAs(psStaff())->post('/work-hours/paper', psSheet($person, ['scan' => $file]))->assertSessionHasErrors('scan');
    expect(PaperSheet::query()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'too big' => fn () => UploadedFile::fake()->create('sheet.png', 5121, 'image/png'),
    'svg' => fn () => UploadedFile::fake()->create('sheet.svg', 10, 'image/svg+xml'),
    'html' => fn () => UploadedFile::fake()->create('sheet.html', 10, 'text/html'),
]);

it('prints a sheet with the person, the period, 14 lines and the open task codes', function () {
    [$neighbour, $person] = psNeighbour();
    $open = Task::factory()->approved()->create(['name' => 'Made-up compost turning']);
    $closed = Task::factory()->closed()->create(['name' => 'Made-up closed job']);

    $response = $this->actingAs($neighbour)->get('/work-hours/paper/print?person='.$person->id)->assertOk()
        ->assertSee($person->name)
        ->assertSee('Jan 2027 – Jun 2027')
        ->assertSee('T'.$open->id)
        ->assertSee('Made-up compost turning')
        ->assertDontSee('Made-up closed job')
        ->assertSee('data-print', false);
    expect(substr_count($response->getContent(), 'data-line'))->toBe(14);

    // Blank, for anyone to fill in by hand.
    $this->actingAs($neighbour)->get('/work-hours/paper/print')->assertOk()->assertSee('T'.$open->id)->assertDontSee('<b>'.e($person->name).'</b>', false);

    // Someone else's sheet: only for those who manage sheets.
    [, $other] = psNeighbour();
    $this->actingAs($neighbour)->get('/work-hours/paper/print?person='.$other->id)->assertForbidden();
    $this->actingAs(psStaff('admin-team'))->get('/work-hours/paper/print?person='.$other->id)->assertOk()->assertSee($other->name);
});

it('prints a sheet for the period chosen: the next one, this one, or the last one while it takes hours (#452)', function () {
    [$neighbour, $person] = psNeighbour();
    $options = function (string $query = '') use ($neighbour, $person): array {
        $html = $this->actingAs($neighbour)->get('/work-hours/paper/print?person='.$person->id.$query)->assertOk()->getContent();
        preg_match('/<p>Period: <b>([^<]+)<\/b>/', $html, $sheet);
        preg_match_all('/<option value="(\d{4}-\d\d-\d\d)"/', $html, $keys);

        return [$sheet[1], $keys[1]];
    };

    WorkHoursRulesFixture::save(['wh.cutoff_days' => '30']);
    expect($options())->toBe(['Jan 2027 – Jun 2027', ['2027-07-01', '2027-01-01', '2026-07-01']])
        ->and($options('&period=2026-07-01')[0])->toBe('Jul 2026 – Dec 2026')
        ->and($options('&period=2027-07-01')[0])->toBe('Jul 2027 – Dec 2027');

    // Past its cut-off the last period takes no more hours, so there is no sheet for it.
    $this->travelTo(CarbonImmutable::parse('2027-02-20 10:00'));
    expect($options()[1])->toBe(['2027-07-01', '2027-01-01']);
    foreach (['2026-07-01', '2027-01-02', 'soon'] as $period) {
        $this->actingAs($neighbour)->get('/work-hours/paper/print?period='.$period)->assertNotFound();
    }
});

it('offers a resident their own sheet or a blank one, and nobody else\'s (#452)', function () {
    [$neighbour, $person] = psNeighbour();
    [, $other] = psNeighbour();

    $this->actingAs($neighbour)->get('/work-hours/paper/print')->assertOk()
        ->assertSee('<option value="'.$person->id.'"', false)
        ->assertDontSee('<option value="'.$other->id.'"', false);
});

it('offers whoever enters sheets only the people who can do hours in the chosen period (#478)', function () {
    WorkHoursRulesFixture::save(['wh.cutoff_days' => '30']);
    [, $here] = psNeighbour();
    $lived = function (string $in, ?string $out, string $role = 'tenant'): Contact {
        $person = Contact::factory()->create();
        Occupancy::factory()->create(['contact_id' => $person->id, 'role' => $role, 'moved_in' => $in, 'moved_out' => $out]);

        return $person;
    };
    $leftLastPeriod = $lived('2020-01-01', '2026-09-01');
    $leftLongAgo = $lived('2015-01-01', '2018-01-01');
    $visitor = $lived('2026-01-01', null, 'visitor');
    $neverHere = Contact::factory()->create();
    $this->actingAs(psStaff('admin-team'));
    $offered = function (string $query): array {
        $html = $this->get('/work-hours/paper/print?'.$query)->assertOk()->getContent();
        preg_match('/<select name="person".*?<\/select>/s', $html, $select);
        preg_match_all('/<option value="(\d+)"/', $select[0], $ids);

        return array_map(intval(...), $ids[1]);
    };

    expect($offered('period=2027-01-01'))->toBe([$here->id])
        ->and($offered('period=2026-07-01'))->toEqualCanonicalizing([$here->id, $leftLastPeriod->id])
        ->and($offered('period=2027-07-01'))->toBe([$here->id]);

    // The period moves on without them: the sheet is blank, and says why.
    $this->get("/work-hours/paper/print?person={$leftLastPeriod->id}&period=2026-07-01")->assertOk()->assertSee('<b>'.e($leftLastPeriod->name).'</b>', false);
    $this->get("/work-hours/paper/print?person={$leftLastPeriod->id}&period=2027-01-01")->assertOk()
        ->assertDontSee('<b>'.e($leftLastPeriod->name).'</b>', false)
        ->assertSee($leftLastPeriod->name.' neither lived at Bend nor owned a lot there in Jan 2027 – Jun 2027');
});

it('gives a resident a button to their own sheet on Record time (#478)', function () {
    [$neighbour, $person] = psNeighbour();

    $this->actingAs($neighbour)->get('/work-hours/record')->assertOk()->assertSee('Print a paper sheet')
        ->assertSee('href="/work-hours/paper/print?person='.$person->id.'"', false);
});

it('withdraws a wrongly logged sheet with a reason, keeps it listed struck through, and takes no lines on it', function () {
    [, $person] = psNeighbour();
    $bookkeeper = psStaff('bookkeepers');
    $task = Task::factory()->approved()->create();
    $sheet = psLogged($bookkeeper, $person);

    $this->actingAs($bookkeeper)->get('/work-hours/paper/'.$sheet->id)->assertSee('action="/work-hours/paper/'.$sheet->id.'/withdraw"', false);
    $this->actingAs($bookkeeper)->post('/work-hours/paper/'.$sheet->id.'/withdraw', ['reason' => ' '])->assertSessionHasErrors('reason');
    $this->actingAs($bookkeeper)->post('/work-hours/paper/'.$sheet->id.'/withdraw', ['reason' => str_repeat('a', 256)])->assertSessionHasErrors('reason');
    expect($sheet->fresh()->withdrawn_at)->toBeNull();

    $this->actingAs($bookkeeper)->post('/work-hours/paper/'.$sheet->id.'/withdraw', ['reason' => 'Made-up: logged for the wrong person'])
        ->assertRedirect('/work-hours/paper/'.$sheet->id)->assertSessionHasNoErrors();

    $sheet->refresh();
    expect($sheet->withdrawn_at)->not->toBeNull()
        ->and($sheet->withdrawn_by)->toBe($bookkeeper->id)
        ->and($sheet->withdrawal_reason)->toBe('Made-up: logged for the wrong person')
        ->and(AuditEntry::query()->where('subject_type', PaperSheet::class)->where('subject_id', $sheet->id)->where('action', 'withdraw')->exists())->toBeTrue()
        ->and(PaperSheet::query()->count())->toBe(1);

    $this->actingAs($bookkeeper)->get('/work-hours/paper')->assertSee($sheet->ref)->assertSee('line-through')->assertSee('Made-up: logged for the wrong person');
    $this->actingAs($bookkeeper)->get('/work-hours/paper/'.$sheet->id)->assertSee('Withdrawn')->assertSee('Made-up: logged for the wrong person')
        ->assertDontSee('action="/work-hours/paper/'.$sheet->id.'/withdraw"', false);

    $this->actingAs($bookkeeper)->post('/work-hours/paper/'.$sheet->id.'/withdraw', ['reason' => 'Again'])->assertSessionHasErrors('sheet');
    $this->actingAs($bookkeeper)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-08', 'hours' => '2'])
        ->assertSessionHasErrors('paper_sheet_id');
    expect(Entry::query()->count())->toBe(0);
});

it('refuses to withdraw a sheet while it has lines that count, until they are withdrawn', function () {
    [, $person] = psNeighbour();
    $treasurer = psStaff();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $person, '2020-01-01');
    $sheet = psLogged($treasurer, $person);
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-08', 'hours' => '2'])->assertSessionHasNoErrors();

    $this->actingAs($treasurer)->get('/work-hours/paper/'.$sheet->id)->assertDontSee('action="/work-hours/paper/'.$sheet->id.'/withdraw"', false);
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/withdraw', ['reason' => 'Made-up mistake'])
        ->assertSessionHasErrors(['sheet' => 'This sheet has lines that count. Withdraw its lines first (only someone who may withdraw any entry can), then the sheet.']);
    expect($sheet->fresh()->withdrawn_at)->toBeNull();

    $this->actingAs($treasurer)->post('/work-hours/entries/'.Entry::query()->sole()->id.'/withdraw', ['reason' => 'Made-up mistake']);
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/withdraw', ['reason' => 'Made-up mistake'])->assertSessionHasNoErrors();
    expect($sheet->fresh()->withdrawn_at)->not->toBeNull();
});

it('keeps the Auditor and residents from withdrawing a sheet', function () {
    [$neighbour, $person] = psNeighbour();
    $sheet = psLogged(psStaff(), $person);

    $this->actingAs(psStaff('auditors'))->post('/work-hours/paper/'.$sheet->id.'/withdraw', ['reason' => 'Made-up'])->assertForbidden();
    $this->actingAs($neighbour)->post('/work-hours/paper/'.$sheet->id.'/withdraw', ['reason' => 'Made-up'])->assertForbidden();
    expect($sheet->fresh()->withdrawn_at)->toBeNull();
});

it('lists the sheets fifty to a page, newest first (#208)', function () {
    [, $person] = psNeighbour();
    foreach (range(1, 51) as $n) {
        PaperSheet::factory()->create(['ref' => sprintf('P-2026-%03d', $n), 'contact_id' => $person->id, 'received_date' => CarbonImmutable::parse('2026-01-01')->addDays($n)->toDateString()]);
    }

    $this->actingAs(psStaff())->get('/work-hours/paper')->assertOk()->assertSee('P-2026-051')->assertSee('P-2026-002')->assertDontSee('P-2026-001')->assertSee('?page=2', false);
    $this->actingAs(psStaff())->get('/work-hours/paper?page=2')->assertOk()->assertSee('P-2026-001')->assertDontSee('P-2026-051');
});

it('brings wh.paper_sheet_log_days into the existing versions blank, and seeds 7 for a new BMS (#202)', function () {
    $files = glob(base_path('modules/WorkHours/database/migrations/*_add_paper_sheet_log_days_setting.php'));
    expect($files)->toHaveCount(1);
    $held = PolicyVersion::query()->sole();
    // A version written before the setting was defined.
    $old = PolicyFixture::accept('work-contributions', ['wh.period_months' => '6', 'wh.period_starts' => '1,7'], '2027-01-01');
    $migration = require $files[0];

    $migration->up();

    expect($old->values()['wh.paper_sheet_log_days'])->toBe('')
        ->and($held->values()['wh.paper_sheet_log_days'])->toBe('7')
        ->and(PolicySeeding::values('work-contributions')['wh.paper_sheet_log_days'])->toBe('7');
    $migration->up();
    expect(PolicyVersionSetting::query()->where('policy_version_id', $old->id)->where('setting_key', 'wh.paper_sheet_log_days')->count())->toBe(1);
});

it('asks why a sheet line is withdrawn in a pop-up behind a Withdraw button, and reopens it when refused', function () {
    [, $person] = psNeighbour();
    $treasurer = psStaff();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $person, '2020-01-01');
    $sheet = psLogged($treasurer, $person);
    $this->actingAs($treasurer)->post('/work-hours/paper/'.$sheet->id.'/lines', ['task_id' => $task->id, 'work_date' => '2027-01-08', 'hours' => '2'])->assertSessionHasNoErrors();
    $entry = Entry::query()->sole();
    $id = "withdraw-entry-{$entry->id}";
    $page = '/work-hours/paper/'.$sheet->id;

    $html = $this->get($page)->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"{$id}\"")
        ->and(Str::before($html, "<dialog id=\"{$id}\""))->not->toContain('name="reason"')
        ->and(Str::between($html, "<dialog id=\"{$id}\"", '</dialog>'))->toContain('name="reason"');

    $this->followingRedirects()->from($page)->post("/work-hours/entries/{$entry->id}/withdraw", ['reason' => ' ', 'back' => $page, 'dialog' => $id])
        ->assertOk()->assertSee("<dialog id=\"{$id}\" data-open-on-load", false);
});

it('keeps the log a sheet form behind a button and opens it again when a save is refused', function () {
    $this->actingAs(psStaff());

    $html = $this->get('/work-hours/paper')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="log-sheet"')
        ->and(Str::before($html, '<dialog id="log-sheet"'))->not->toContain('name="hours_on_sheet"');
    $this->followingRedirects()->from('/work-hours/paper')->post('/work-hours/paper', ['contact_id' => '', 'dialog' => 'log-sheet'])
        ->assertOk()->assertSee('<dialog id="log-sheet" data-open-on-load', false);
});

it('keeps the withdraw and mark entered forms of a sheet behind buttons', function () {
    [, $person] = psNeighbour();
    $sheet = psLogged(psStaff(), $person);
    $page = '/work-hours/paper/'.$sheet->id;
    $outside = fn (string $html): string => preg_replace('#<dialog.*?</dialog>#s', '', $html);

    $html = $this->actingAs(psStaff())->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="withdraw-sheet"')->toContain('data-dialog-open="mark-entered"')
        ->and($outside($html))->not->toContain('name="reason"');
    $this->followingRedirects()->from($page)->post($page.'/withdraw', ['reason' => '', 'dialog' => 'withdraw-sheet'])
        ->assertOk()->assertSee('<dialog id="withdraw-sheet" data-open-on-load', false);
});

it('enters a line through a pop-up at the top of the lines, and reopens it with what was typed when refused (#393)', function () {
    [, $person] = psNeighbour();
    $treasurer = psStaff();
    $sheet = psLogged($treasurer, $person);
    $page = '/work-hours/paper/'.$sheet->id;

    $html = $this->actingAs($treasurer)->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="enter-line"')
        ->and(Str::before($html, '<dialog id="enter-line"'))->not->toContain('name="work_date"')
        ->and(strpos($html, 'data-dialog-open="enter-line"'))->toBeGreaterThan(strpos($html, 'id="lines-heading"'));

    // No task picked: refused, the pop-up opens again with the hours still in it.
    $this->followingRedirects()->from($page)
        ->post($page.'/lines', ['work_date' => '2027-01-08', 'hours' => '2.5', 'dialog' => 'enter-line'])
        ->assertOk()
        ->assertSee('<dialog id="enter-line" data-open-on-load', false)
        ->assertSee('value="2.5"', false);
});

it('offers a sheet only to people who lived at Bend or owned a lot there while its dates were open, and refuses anyone else (#417)', function () {
    $treasurer = psStaff();
    [, $here] = psNeighbour();
    $gone = Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Gone']);
    Occupancy::factory()->create(['contact_id' => $gone->id, 'moved_in' => '2010-01-01', 'moved_out' => '2020-01-01']);
    $this->actingAs($treasurer);

    $this->get('/work-hours/paper')->assertOk()
        ->assertSee('hx-get="/work-hours/paper/people"', false)->assertSee($here->name)->assertDontSee('Madeup Gone');
    $this->get('/work-hours/paper/people?received_date=2019-06-01')->assertOk()->assertSee('Madeup Gone');

    $this->post('/work-hours/paper', psSheet($gone))
        ->assertSessionHasErrors(['contact_id' => "Pick someone who lived at Bend or owned a lot there while the sheet's dates were open."]);
    expect(PaperSheet::query()->count())->toBe(0);
});

it('lists whom a line counts for by the line\'s date (#417)', function () {
    $treasurer = psStaff();
    [, $person] = psNeighbour();
    Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Outsider']);
    $leaver = Contact::factory()->create(['first_name' => 'Madeup', 'last_name' => 'Leaver']);
    Occupancy::factory()->create(['contact_id' => $leaver->id, 'moved_in' => '2020-01-01', 'moved_out' => '2027-01-10']);
    $sheet = psLogged($treasurer, $person);

    $html = $this->actingAs($treasurer)->get('/work-hours/paper/'.$sheet->id)->assertOk()->getContent();
    preg_match('/<select name="credit_contact_id".*?<\/select>/s', $html, $list);
    expect($html)->toContain('hx-get="/work-hours/paper/'.$sheet->id.'/counts-for"')
        ->and($list[0])->not->toContain('Madeup Leaver')->not->toContain('Madeup Outsider');
    $this->get('/work-hours/paper/'.$sheet->id.'/counts-for?work_date=2027-01-05')->assertOk()
        ->assertSee('Madeup Leaver')->assertDontSee('Madeup Outsider');
});
