<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Reports\HouseholdTasks;
use Modules\WorkHours\Reports\PeriodTasks;
use Tests\Support\WorkHoursRulesFixture;

// From a period to its households, their tasks and their people (#444).

beforeEach(function () {
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-03-20 10:00'));
});

function htHousehold(string $lotNo, string $label): Household
{
    return Household::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => $lotNo])->id, 'label' => $label]);
}

function htPerson(string $first): Contact
{
    return Contact::factory()->create(['first_name' => $first, 'last_name' => 'Madeup']);
}

/** @param  array<string, mixed>  $more */
function htLives(Contact $person, Household $household, string $from = '2020-01-01', array $more = []): void
{
    Occupancy::factory()->create($more + ['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => $from]);
}

/** @param  array<string, mixed>  $more */
function htHours(Contact $person, Task $task, float $hours, string $date = '2027-01-10', array $more = []): Entry
{
    return Entry::factory()->create($more + ['worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'task_id' => $task->id, 'hours' => $hours, 'work_date' => $date]);
}

function htReport(): HouseholdTasks
{
    return HouseholdTasks::for(app(PeriodCalendar::class)->fromKey('2027-01-01'), app(RegisterReader::class));
}

it('lists every household with its people and hours, in lot order, and the people who live in none', function () {
    $ten = htHousehold('10', 'Top house');
    $two = htHousehold('2', 'Creek house');
    [$ann, $ben, $cleo] = [htPerson('Ann'), htPerson('Ben'), htPerson('Cleo')];
    htLives($ann, $two);
    htLives($ben, $ten);
    $prune = Task::factory()->create(['name' => 'Prune']);
    htHours($ann, $prune, 3);
    htHours($cleo, $prune, 1.5);

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get('/work-hours/periods/2027-01-01/households')->assertOk()
        // Ben did nothing, and is listed all the same.
        ->assertSeeInOrder(['Lot 2', 'Creek house', 'Ann Madeup', 'Lot 10', 'Top house', 'Ben Madeup', 'Living in no household', 'Cleo Madeup'])
        ->assertSee("href=\"/work-hours/periods/2027-01-01/households/{$two->id}\"", false)
        ->assertSee("href=\"/work-hours/periods/2027-01-01/people/{$cleo->id}\"", false);
});

it('shows the tasks of one household and who did each', function () {
    $home = htHousehold('2', 'Creek house');
    [$ann, $ben, $other] = [htPerson('Ann'), htPerson('Ben'), htPerson('Otto')];
    htLives($ann, $home);
    htLives($ben, $home);
    $prune = Task::factory()->create(['name' => 'Prune']);
    $paint = Task::factory()->create(['name' => 'Paint']);
    htHours($ann, $prune, 3);
    htHours($ann, $prune, 1);
    htHours($ben, $prune, 0.5);
    htHours($ben, $paint, 2);
    htHours($other, Task::factory()->create(['name' => 'Elsewhere']), 9);

    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get("/work-hours/periods/2027-01-01/households/{$home->id}")->assertOk()
        ->assertSee('Creek house')
        ->assertSeeInOrder([$prune->place(), $prune->name, 'Ann Madeup', 'Ben Madeup', $paint->place(), $paint->name, 'Ben Madeup'])
        ->assertDontSee('Otto')->assertDontSee('Elsewhere');

    $line = htReport()->household($home->id);
    expect($line->hours->toFloat())->toBe(6.5)
        ->and($line->tasks[0]->hours->toFloat())->toBe(4.5)
        ->and($line->tasks[0]->people[0]->hours->toFloat())->toBe(4.0)
        ->and($line->tasks[0]->people[0]->entries)->toBe(2);
});

it('shows one person\'s entries by task, and the work they did for somebody else apart', function () {
    [$ann, $ben] = [htPerson('Ann'), htPerson('Ben')];
    htLives($ann, htHousehold('2', 'Creek house'));
    $prune = Task::factory()->create(['name' => 'Prune']);
    htHours($ann, $prune, 3, more: ['note' => 'The old plum tree']);
    htHours($ann, $prune, 2, '2027-02-01', ['credit_contact_id' => $ben->id, 'note' => 'Given to Ben']);
    htHours($ann, $prune, 7, '2026-12-01', ['note' => 'Another period']);

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get("/work-hours/periods/2027-01-01/people/{$ann->id}")->assertOk()
        ->assertSeeInOrder(['Ann Madeup', 'Lot 2', 'Creek house', $prune->place(), 'Prune', 'The old plum tree', 'Worked for somebody else', 'Given to Ben', 'Ben Madeup'])
        ->assertDontSee('Another period');

    $tasks = HouseholdTasks::tasksOf(app(PeriodCalendar::class)->fromKey('2027-01-01'), $ann);
    expect($tasks)->toHaveCount(1)->and($tasks[0]->hours->toFloat())->toBe(3.0);
});

it('puts each entry in the household the person lived in on the day, so a mover is never counted twice', function () {
    $old = htHousehold('1', 'Old house');
    $new = htHousehold('2', 'New house');
    $ann = htPerson('Ann');
    htLives($ann, $old, '2020-01-01', ['moved_out' => '2027-02-01']);
    htLives($ann, $new, '2027-02-01');
    $task = Task::factory()->create();
    htHours($ann, $task, 3, '2027-01-31');
    htHours($ann, $task, 4, '2027-02-01');

    expect(htReport()->household($old->id)->hours->toFloat())->toBe(3.0)
        ->and(htReport()->household($new->id)->hours->toFloat())->toBe(4.0);
});

it('takes a person\'s home over a stay elsewhere on the same day', function () {
    $home = htHousehold('1', 'Home');
    $visited = htHousehold('2', 'Visited');
    $ann = htPerson('Ann');
    htLives($ann, $home);
    htLives($ann, $visited, '2027-01-01', ['role' => 'house_sitter']);
    htHours($ann, Task::factory()->create(), 3);

    expect(htReport()->household($home->id)->hours->toFloat())->toBe(3.0)
        ->and(htReport()->household($visited->id)->hours->toFloat())->toBe(0.0);
});

it('adds up to the hours of Tasks this period', function () {
    $ann = htPerson('Ann');
    htLives($ann, htHousehold('1', 'Home'));
    $task = Task::factory()->create();
    htHours($ann, $task, 3);
    htHours(htPerson('Cleo'), $task, 1.25);
    // Carried into this period from the one before: it counts here, with the household lived in on the day.
    htHours($ann, $task, 2, '2026-12-20', ['count_in_period' => '2027-01-01']);
    htHours($ann, $task, 50, more: ['withdrawn_at' => now(), 'withdrawal_reason' => 'Entered twice']);
    htHours($ann, Task::factory()->create(['status' => 'declined']), 60);

    $report = htReport();
    $tasks = array_sum(array_map(fn (array $head): float => $head['total']->toFloat(), PeriodTasks::for(app(PeriodCalendar::class)->fromKey('2027-01-01'))));
    expect($report->total()->toFloat())->toBe(6.25)->and($tasks)->toBe(6.25)
        ->and($report->households[0]->hours->toFloat())->toBe(5.0);
});

it('opens for the Finance and Admin Teams only, and only they see the way in', function (string $group, bool $allowed) {
    $home = htHousehold('1', 'Home');
    $ann = htPerson('Ann');
    $user = Contact::factory()->inGroup($group)->create();

    foreach (['households', "households/{$home->id}", "people/{$ann->id}"] as $page) {
        $this->actingAs($user)->get("/work-hours/periods/2027-01-01/{$page}")->assertStatus($allowed ? 200 : 403);
    }
    if (in_array($group, ['finance-team', 'admin-team', 'bookkeepers', 'auditors'], true)) {
        $overview = $this->actingAs($user)->get('/work-hours/periods/2027-01-01')->assertOk();
        $allowed ? $overview->assertSee('/2027-01-01/households"', false) : $overview->assertDontSee('/2027-01-01/households"', false);
    }
})->with([
    ['finance-team', true], ['admin-team', true], ['bookkeepers', false], ['auditors', false],
    ['convenors', false], ['residents', false], ['house-sitters', false],
]);

it('changes the period on each page, and knows no household or person that is not there', function () {
    $user = Contact::factory()->inGroup('admin-team')->create();
    $go = '/work-hours/periods/go?period=2026-07-01&to=';

    $this->actingAs($user)->get($go.'households')->assertRedirect('/work-hours/periods/2026-07-01/households');
    $this->get($go.'household&household=7')->assertRedirect('/work-hours/periods/2026-07-01/households/7');
    $this->get($go.'person&person=8')->assertRedirect('/work-hours/periods/2026-07-01/people/8');
    $this->get($go.'household')->assertNotFound();
    $this->get($go.'person&person=x')->assertNotFound();
    $this->get('/work-hours/periods/2027-01-01/households/999999')->assertNotFound();
    $this->get('/work-hours/periods/2027-01-01/people/999999')->assertNotFound();
});

it('says under which lot the hours are of someone who has two homes at once (#446)', function () {
    $own = htHousehold('5', 'Own house');
    $rented = htHousehold('4', 'Rented house');
    $ann = htPerson('Ann');
    htLives($ann, $rented, '2015-05-01');
    htLives($ann, $own, '2021-08-20', ['role' => 'owner']);
    htHours($ann, Task::factory()->create(), 30);

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $this->get('/work-hours/periods/2027-01-01/households')->assertOk()->assertSeeInOrder(['Lot 4', 'Ann Madeup', 'Hours are listed under Lot 5', 'Lot 5', 'Ann Madeup', '30']);
    $this->get("/work-hours/periods/2027-01-01/households/{$rented->id}")->assertOk()->assertSee('Hours are listed under Lot 5');
    $this->get("/work-hours/periods/2027-01-01/households/{$own->id}")->assertOk()->assertDontSee('Hours are listed under');
});
