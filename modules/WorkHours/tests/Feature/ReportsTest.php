<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Person;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\UnapprovedTasks;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    RulesFixture::save(['wh.billing_on' => 'yes']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function rpUser(AccessLevel $level): Contact
{
    return Contact::factory()->level($level)->create();
}

function rpPerson(string $first, string $last): Person
{
    return Person::factory()->create(['first_name' => $first, 'last_name' => $last, 'birth_date' => '1980-01-01']);
}

function rpHours(Task $task, Person $person, float $hours, string $date = '2027-01-10'): void
{
    Entry::factory()->create(['task_id' => $task->id, 'worker_person_id' => $person->id, 'credit_person_id' => $person->id, 'hours' => $hours, 'work_date' => $date]);
}

/** Two unapproved tasks (53 h), one approved task (10 h), a declined one and one outside the period. */
function rpScene(): array
{
    $garden = Project::factory()->create(['group_id' => Group::factory()->create(['name' => 'Gardens'])->id, 'name' => 'Orchard']);
    $hall = Project::factory()->create(['group_id' => Group::factory()->create(['name' => 'Hall'])->id, 'name' => 'Roof']);
    $ann = rpPerson('Annabel', 'Zzquux');
    $bob = rpPerson('Bertram', 'Yyquux');

    $prune = Task::factory()->state(['approved_by' => null, 'approved_at' => null, 'name' => 'Prune the trees'])->create(['project_id' => $garden->id]);
    $paint = Task::factory()->state(['approved_by' => null, 'approved_at' => null, 'name' => 'Paint the fascia'])->create(['project_id' => $hall->id]);
    $mow = Task::factory()->create(['project_id' => $garden->id, 'name' => 'Mow the verge']);
    $nope = Task::factory()->declined()->create(['project_id' => $garden->id, 'name' => 'Declined chore']);

    rpHours($prune, $ann, 30);
    rpHours($prune, $bob, 3);
    rpHours($paint, $ann, 20);
    rpHours($mow, $bob, 10);
    rpHours($nope, $bob, 7);
    rpHours($prune, $bob, 9, '2026-12-10');

    return [$ann, $bob];
}

it('totals the hours on unapproved tasks with each task, its hours and people', function () {
    rpScene();

    $this->actingAs(rpUser(AccessLevel::Secretary))->get('/work-hours/periods/2027-01-01/unapproved')
        ->assertOk()
        ->assertSeeInOrder(['Hours on unapproved tasks', '53'])
        ->assertSeeInOrder(['Gardens', 'Prune the trees', 'Orchard', '33', '2'])
        ->assertSeeInOrder(['Hall', 'Paint the fascia', 'Roof', '20', '1'])
        ->assertDontSee('Mow the verge')
        ->assertDontSee('Declined chore');

    expect(UnapprovedTasks::for(app(PeriodCalendar::class)->fromKey('2027-01-01'))['total'])->toBe(53.0);
});

it('leaves withdrawn entries and withdrawn tasks out of the unapproved total', function () {
    [$ann] = rpScene();
    $task = Task::factory()->state(['approved_by' => null, 'approved_at' => null])->create(['project_id' => Project::query()->first()->id]);
    rpHours($task, $ann, 5);
    $task->withdraw('Mistake');
    Entry::query()->where('hours', 30)->first()->withdraw('Wrong');

    $this->actingAs(rpUser(AccessLevel::Auditor))->get('/work-hours/periods/2027-01-01/unapproved')
        ->assertOk()->assertSeeInOrder(['Hours on unapproved tasks', '23']);
});

it('names no person on either page', function () {
    rpScene();
    $user = rpUser(AccessLevel::Treasurer);

    foreach (['unapproved', 'summary'] as $page) {
        $html = $this->actingAs($user)->get("/work-hours/periods/2027-01-01/{$page}")->assertOk()->getContent();
        foreach (['Annabel', 'Zzquux', 'Bertram', 'Yyquux'] as $name) {
            expect($html)->not->toContain($name);
        }
        expect(strtolower($html))->not->toContain('added by');
    }
});

it('lets the Secretary and Auditor read both pages and keeps others out', function () {
    foreach ([AccessLevel::Secretary, AccessLevel::Auditor, AccessLevel::Treasurer, AccessLevel::Bookkeeper] as $level) {
        foreach (['unapproved', 'summary'] as $page) {
            $this->actingAs(rpUser($level))->get("/work-hours/periods/2027-01-01/{$page}")->assertOk();
        }
    }
    foreach ([AccessLevel::Neighbour, AccessLevel::Convenor] as $level) {
        foreach (['unapproved', 'summary'] as $page) {
            $this->actingAs(rpUser($level))->get("/work-hours/periods/2027-01-01/{$page}")->assertForbidden();
        }
    }
});

it('gives 404 for a start that is not a period', function () {
    $this->actingAs(rpUser(AccessLevel::Secretary))->get('/work-hours/periods/2027-02-01/summary')->assertNotFound();
    $this->actingAs(rpUser(AccessLevel::Secretary))->get('/work-hours/periods/nonsense/unapproved')->assertNotFound();
});

it('shows a summary that matches the overview totals, with hours per group', function () {
    $lot = Lot::factory()->create(['lot_no' => '1']);
    $home = Household::factory()->create(['lot_id' => $lot->id]);
    $ann = rpPerson('Annabel', 'Zzquux');
    Occupancy::factory()->create(['person_id' => $ann->id, 'household_id' => $home->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $project = Project::factory()->create(['group_id' => Group::factory()->create(['name' => 'Gardens'])->id]);
    rpHours(Task::factory()->create(['project_id' => $project->id]), $ann, 6);

    $period = app(PeriodCalendar::class)->fromKey('2027-01-01');
    $rules = WorkHoursRules::forPeriod($period, app(PolicySettings::class));
    $totals = (new ObligationCalculator($rules))
        ->overview(app(PeriodFactsReader::class)->read($period, app(PeriodCalendar::class)))->totals();

    expect($totals['owed'])->toBe(20.0)->and($totals['done'])->toBe(6.0)->and($totals['short'])->toBe(14.0);

    $this->actingAs(rpUser(AccessLevel::Secretary))->get('/work-hours/periods/2027-01-01/summary')
        ->assertOk()
        ->assertSeeInOrder(['Hours owed', '20', 'Hours done', '6', 'Hours short', '14', 'Lots short', '1', 'To invoice', '$350.00'])
        ->assertSeeInOrder(['Hours done by group', 'Gardens', '6'])
        ->assertSee('Settings in force')
        ->assertSee('Dollars per hour not worked')
        ->assertSee('$25.00')
        ->assertSee('Printed 20 January 2027')
        ->assertSee('data-print', false)
        ->assertDontSee('csv', false)->assertDontSee('onclick', false);
});

it('hides the invoice figures on the summary when billing is off', function () {
    RulesFixture::save(['wh.billing_on' => 'no'], '2027-01-01');

    $this->actingAs(rpUser(AccessLevel::Secretary))->get('/work-hours/periods/2027-01-01/summary')
        ->assertOk()->assertDontSee('To invoice')->assertDontSee('Lots short');
});

it('escapes group, project and task names', function () {
    $project = Project::factory()->create(['name' => '<i>Proj</i>', 'group_id' => Group::factory()->create(['name' => '<b>Grp</b>'])->id]);
    $task = Task::factory()->state(['approved_by' => null, 'approved_at' => null, 'name' => '<u>Task</u>'])->create(['project_id' => $project->id]);
    rpHours($task, rpPerson('Cy', 'Quux'), 2);

    $html = $this->actingAs(rpUser(AccessLevel::Secretary))->get('/work-hours/periods/2027-01-01/unapproved')->assertOk()->getContent();
    expect($html)->toContain('&lt;b&gt;Grp&lt;/b&gt;')->and($html)->not->toContain('<b>Grp</b>')
        ->and($html)->toContain('&lt;u&gt;Task&lt;/u&gt;')->and($html)->toContain('&lt;i&gt;Proj&lt;/i&gt;');
});

it('puts the unapproved link and total on the overview for those who may see reports', function () {
    rpScene();

    $this->actingAs(rpUser(AccessLevel::Bookkeeper))->get('/work-hours/periods/2027-01-01')
        ->assertOk()
        ->assertSee('/work-hours/periods/2027-01-01/unapproved', false)
        ->assertSeeInOrder(['Hours on unapproved tasks', '53'])
        ->assertSee('data-print', false);

    $this->actingAs(rpUser(AccessLevel::Auditor))->get('/work-hours/periods/2027-01-01')->assertOk()->assertSee('/unapproved', false);
});

it('gives the Secretary a GM reports link that opens the current period\'s summary', function () {
    $secretary = rpUser(AccessLevel::Secretary);

    $this->actingAs($secretary)->get('/')->assertSee('href="/work-hours/reports"', false);
    $this->actingAs($secretary)->get('/work-hours/reports')->assertRedirect('/work-hours/periods/2027-01-01/summary');
    $this->actingAs(rpUser(AccessLevel::Neighbour))->get('/work-hours/reports')->assertForbidden();
    $this->actingAs(rpUser(AccessLevel::Neighbour))->get('/')->assertDontSee('href="/work-hours/reports"', false);
});

it('tells the meeting that hours on unapproved tasks count already', function () {
    rpScene();

    $this->actingAs(rpUser(AccessLevel::Secretary))->get('/work-hours/periods/2027-01-01/unapproved')
        ->assertOk()
        ->assertSee('Hours on these tasks count already. Approval only records that a convenor looked at the task.')
        ->assertDontSee('count towards nobody');
});

it('lets the Treasurer follow an unapproved task to its entries in the period, from a link the printout leaves out', function () {
    [$ann, $bob] = rpScene();
    $prune = Task::query()->where('name', 'Prune the trees')->sole();
    $struck = Entry::factory()->create(['task_id' => $prune->id, 'worker_person_id' => $bob->id, 'credit_person_id' => $ann->id, 'hours' => 4, 'work_date' => '2027-01-12']);
    $struck->withdraw('Made-up: entered twice');
    $treasurer = rpUser(AccessLevel::Treasurer);

    $report = $this->actingAs($treasurer)->get('/work-hours/periods/2027-01-01/unapproved')->assertOk()->getContent();
    expect($report)->toMatch('#<a href="/work-hours/periods/2027-01-01/tasks/'.$prune->id.'" class="print:hidden[^"]*">Prune the trees</a>#');
    $this->actingAs(rpUser(AccessLevel::Secretary))->get('/work-hours/periods/2027-01-01/unapproved')
        ->assertDontSee('/work-hours/periods/2027-01-01/tasks/', false);

    $this->actingAs($treasurer)->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)
        ->assertOk()
        ->assertSee('Prune the trees')
        ->assertSeeInOrder(['10 Jan 2027', 'Annabel Zzquux', '30', 'online'])
        ->assertSeeInOrder(['12 Jan 2027', 'Bertram Yyquux', 'Annabel Zzquux', '4', 'Withdrawn', 'Made-up: entered twice'])
        ->assertSee('line-through')
        ->assertDontSee('10 Dec 2026');

    $this->actingAs(rpUser(AccessLevel::Auditor))->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)->assertOk();
    $this->actingAs(rpUser(AccessLevel::Secretary))->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)->assertForbidden();
    $this->actingAs(rpUser(AccessLevel::Neighbour))->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)->assertForbidden();
});
