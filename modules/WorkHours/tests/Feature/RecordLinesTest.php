<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\RecordForm;
use Tests\Support\WorkHoursRulesFixture;

// Record time takes several lines for one task, saved together or not at all (#466).

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function mlnPerson(string $first, string $group = 'residents', ?Household $home = null): Contact
{
    $person = Contact::factory()->inGroup($group)->create(['first_name' => $first, 'last_name' => 'Madeup', 'details_confirmed_at' => now()]);
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01'] + ($home !== null ? ['household_id' => $home->id] : []));

    return $person;
}

function mlnTask(): Task
{
    $group = Group::factory()->create(['name' => 'Made-up Orchard']);

    return Task::factory()->create(['name' => 'Made-up weeding', 'project_id' => Project::factory()->create(['group_id' => $group->id, 'name' => 'Made-up beds'])->id]);
}

function mlnHours(Contact $person, float $hours, string $date = '2027-01-12'): void
{
    Entry::factory()->create(['worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'work_date' => $date, 'hours' => $hours]);
}

it('saves every line on the one task, and says so once', function () {
    $me = mlnPerson('Mia');
    $task = mlnTask();

    // The numbers may have gaps: a line in between was removed on the page.
    $this->actingAs($me)->post('/work-hours/record', RecordForm::lines(['task_id' => $task->id], [
        0 => ['work_date' => '2027-01-15', 'hours' => '2', 'note' => 'Made-up north side'],
        2 => ['work_date' => '2027-01-10', 'hours' => '1.5', 'note' => ''],
        3 => ['work_date' => '2027-01-12', 'hours' => '0.25', 'note' => null],
    ]))->assertRedirect('/work-hours/record')
        ->assertSessionHas('status', "Recorded 3.75 hours in 3 lines. You're now a member of Made-up Orchard too.");

    expect(Entry::query()->orderBy('work_date')->get()->map(fn (Entry $e) => [$e->task_id, $e->work_date->toDateString(), (float) $e->hours, $e->note])->all())->toBe([
        [$task->id, '2027-01-10', 1.5, null], [$task->id, '2027-01-12', 0.25, null], [$task->id, '2027-01-15', 2.0, 'Made-up north side'],
    ])->and(GroupMembership::query()->whereNull('withdrawn_at')->where('contact_id', $me->id)->sole()->from_date->toDateString())->toBe('2027-01-10');
});

it('saves nothing when one line is refused, and brings every line back with its own problem', function () {
    $me = mlnPerson('Mia');
    $sent = RecordForm::lines(['task_id' => mlnTask()->id], [
        0 => ['work_date' => '2027-01-15', 'hours' => '2', 'note' => 'Made-up north side'],
        4 => ['work_date' => '2027-01-21', 'hours' => '1', 'note' => 'Made-up tomorrow'],
    ]);

    $this->actingAs($me)->post('/work-hours/record', $sent)
        ->assertSessionHasErrors(['lines.4.work_date' => 'Hours can be recorded only for today or earlier.'])
        ->assertSessionDoesntHaveErrors(['lines.0.work_date', 'lines.0.hours']);
    expect(Entry::query()->count())->toBe(0)->and(GroupMembership::query()->count())->toBe(0);

    $html = (string) $this->from('/work-hours/record')->followingRedirects()->post('/work-hours/record', $sent)->assertOk()
        ->assertSee('Nothing is saved yet.')->getContent();
    expect($html)->toContain('value="Made-up north side"')->toContain('value="Made-up tomorrow"')
        ->and(Str::before(Str::after($html, 'aria-label="Line 2"'), '<template'))->toContain('Hours can be recorded only for today or earlier.')
        ->and(Str::before(Str::after($html, 'aria-label="Line 1"'), 'aria-label="Line 2"'))->not->toContain('Hours can be recorded only')
        ->and(substr_count($html, 'Hours can be recorded only for today or earlier.'))->toBe(1);
});

it('checks a line against the ones above it: a double, and the day\'s maximum', function () {
    $me = mlnPerson('Mia');
    $task = ['task_id' => mlnTask()->id];
    $this->actingAs($me);

    $twice = [['work_date' => '2027-01-15', 'hours' => '2'], ['work_date' => '2027-01-15', 'hours' => '3']];
    $this->post('/work-hours/record', RecordForm::lines($task, $twice))->assertSessionHasErrors('lines.1.doubles')->assertSessionDoesntHaveErrors('lines.0.doubles');
    $twice[1]['not_a_double'] = '1';
    $this->post('/work-hours/record', RecordForm::lines($task, $twice))->assertSessionHasNoErrors();

    $this->post('/work-hours/record', RecordForm::lines($task, [['work_date' => '2027-01-14', 'hours' => '9'], ['work_date' => '2027-01-14', 'hours' => '8', 'not_a_double' => '1']]))
        ->assertSessionHasErrors('lines.1.hours');
    expect(Entry::query()->count())->toBe(2);
});

it('adds a new task once for all its lines, and not at all when one is refused', function () {
    $me = mlnPerson('Mia');
    $new = ['task_id' => 'new:'.Project::factory()->create()->id, 'new_task_name' => 'Made-up pond care'];
    $this->actingAs($me);

    $this->post('/work-hours/record', RecordForm::lines($new, [['work_date' => '2027-01-15', 'hours' => '2'], ['work_date' => '2027-01-14', 'hours' => '40']]))
        ->assertSessionHasErrors('lines.1.hours');
    expect(Task::query()->count())->toBe(0);

    $this->post('/work-hours/record', RecordForm::lines($new, [['work_date' => '2027-01-15', 'hours' => '2'], ['work_date' => '2027-01-14', 'hours' => '4']]))->assertSessionHasNoErrors();
    expect(Entry::query()->pluck('task_id')->all())->toBe([Task::query()->sole()->id, Task::query()->sole()->id]);
});

it('gives each line its own assignment', function () {
    $clerk = mlnPerson('Cleo', 'finance-team');
    [$ann, $ben] = [mlnPerson('Ann'), mlnPerson('Ben')];

    $this->actingAs($clerk)->post('/work-hours/record', RecordForm::lines(['task_id' => mlnTask()->id], [
        ['work_date' => '2027-01-15', 'hours' => '2', 'worker_contact_id' => $ann->id, 'credit_contact_id' => $ben->id],
        ['work_date' => '2027-01-15', 'hours' => '3', 'worker_contact_id' => $ben->id],
        ['work_date' => '2027-01-14', 'hours' => '1'],
    ]))->assertSessionHasErrors('lines.1.doubles');

    $this->post('/work-hours/record', RecordForm::lines(['task_id' => Task::query()->sole()->id], [
        ['work_date' => '2027-01-15', 'hours' => '2', 'worker_contact_id' => $ann->id, 'credit_contact_id' => $ben->id],
        ['work_date' => '2027-01-13', 'hours' => '3', 'worker_contact_id' => $ben->id],
        ['work_date' => '2027-01-14', 'hours' => '1'],
    ]))->assertSessionHasNoErrors();
    expect(Entry::query()->orderBy('id')->get()->map(fn (Entry $e) => [$e->worker_contact_id, $e->credit_contact_id])->all())
        ->toBe([[$ann->id, $ben->id], [$ben->id, $ben->id], [$clerk->id, $clerk->id]]);
});

it('refuses a form without lines, with odd ones, or with too many', function () {
    $this->actingAs(mlnPerson('Mia'));
    $task = ['task_id' => mlnTask()->id];

    $this->post('/work-hours/record', $task)->assertSessionHasErrors(['lines' => 'Give at least one line with a date and hours.']);
    $this->post('/work-hours/record', $task + ['lines' => ['x']])->assertSessionHasErrors('lines.0');
    $this->post('/work-hours/record', $task + ['lines' => 'x'])->assertSessionHasErrors('lines');
    $this->post('/work-hours/record', RecordForm::lines($task, array_fill(0, 32, ['work_date' => '2027-01-15', 'hours' => '0.1'])))
        ->assertSessionHasErrors(['lines' => 'Record at most 31 lines at a time.']);
    expect(Entry::query()->count())->toBe(0);
});

it('hides the assignment behind a button on every line, open once something is chosen', function () {
    $clerk = mlnPerson('Cleo', 'finance-team');
    $ann = mlnPerson('Ann');
    $this->actingAs($clerk);

    $html = (string) $this->get('/work-hours/record')->assertOk()->assertSee('Add more')->assertDontSee('Scope')->getContent();
    expect(substr_count($html, 'Change assignment'))->toBe(2) // the line, and the one the page copies
        ->and($html)->not->toMatch('/<details[^>]*data-repeat-keep[^>]* open/');

    $html = (string) $this->from('/work-hours/record')->followingRedirects()->post('/work-hours/record', RecordForm::lines(['task_id' => ''], [
        ['work_date' => '2027-01-15', 'hours' => '2', 'worker_contact_id' => $ann->id],
    ]))->getContent();
    expect($html)->toMatch('/<details[^>]*data-repeat-keep[^>]* open/')->toContain('<option value="'.$ann->id.'" selected');
});

it('shows one\'s own and the household\'s hours, this period and the last, above the entries', function () {
    $home = Household::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => '19'])->id, 'label' => 'Front']);
    [$me, $mate] = [mlnPerson('Mia', home: $home), mlnPerson('Max', home: $home)];
    mlnHours($me, 5);
    mlnHours($mate, 2);
    mlnHours($me, 7, '2026-11-02');
    mlnHours($mate, 4, '2026-11-03');

    $this->actingAs($me)->get('/work-hours/record')->assertOk()->assertSeeInOrder([
        'Recent entries', 'This period', 'Jan 2027', 'Your hours', '5 h', 'of 24', 'Your household', '7 h', 'of 48',
        'Last period', 'Jul 2026', 'Your hours', '7 h', 'Your household', '11 h', 'Entries from',
    ]);
});

it('leaves out the household totals of a lot one owns but does not live on', function () {
    $owner = mlnPerson('Olive');
    $lot = Lot::factory()->create(['lot_no' => '88']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2015-01-01']);
    mlnPerson('Tess', home: Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Rented']));

    $this->actingAs($owner)->get('/work-hours/record')->assertOk()->assertSee('Your household')->assertDontSee('Rented');
});

it('shows a task on two lines: where it belongs, then the task with its note', function () {
    $me = mlnPerson('Mia');
    Entry::factory()->create(['task_id' => mlnTask()->id, 'worker_contact_id' => $me->id, 'credit_contact_id' => $me->id, 'work_date' => '2027-01-15', 'note' => 'Made-up north side']);

    foreach (['/work-hours/record', '/work-hours'] as $page) {
        $html = (string) $this->actingAs($me)->get($page)->assertOk()->getContent();
        expect($html)->toMatch('/<span class="block[^"]*">Made-up Orchard › Made-up beds<\/span>\s*<span class="block[^"]*">\s*<span class="font-semibold">Made-up weeding<\/span>\s*<span>· Made-up north side<\/span>/');
    }
});

it('brings back no more lines than one save takes, and reads the people of a day once', function () {
    $this->actingAs(mlnPerson('Mia'));
    $send = function (int $lines): array {
        $sent = RecordForm::lines(['task_id' => ''], array_fill(0, $lines, ['work_date' => '2027-01-15', 'hours' => '1']));
        $this->from('/work-hours/record')->post('/work-hours/record', $sent)->assertRedirect('/work-hours/record');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $html = (string) $this->get('/work-hours/record')->assertOk()->getContent();

        // One more than the lines: the template the page copies.
        return [substr_count($html, 'data-repeat-line=') - 1, count(DB::getQueryLog())];
    };
    $send(1); // the first visit also reads the settings
    [$two, $queriesForTwo] = $send(2);
    [$many, $queriesForMany] = $send(60);

    expect($two)->toBe(2)->and($many)->toBe(31)->and($queriesForMany)->toBe($queriesForTwo);
});
