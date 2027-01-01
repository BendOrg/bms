<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Groups\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function rpUser(string $level): Contact
{
    return Contact::factory()->inGroup($level)->create();
}

function rpPerson(string $first, string $last): Contact
{
    return Contact::factory()->create(['first_name' => $first, 'last_name' => $last]);
}

function rpHours(Task $task, Contact $person, float $hours, string $date = '2027-01-10'): void
{
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'hours' => $hours, 'work_date' => $date]);
}

/** Three open tasks (63 h), a declined one and one outside the period. */
function rpScene(): array
{
    $garden = Project::factory()->create(['group_id' => Group::factory()->create(['name' => 'Gardens'])->id, 'name' => 'Orchard']);
    $hall = Project::factory()->create(['group_id' => Group::factory()->create(['name' => 'Hall'])->id, 'name' => 'Roof']);
    $ann = rpPerson('Annabel', 'Zzquux');
    $bob = rpPerson('Bertram', 'Yyquux');

    $prune = Task::factory()->state(['name' => 'Prune the trees'])->create(['project_id' => $garden->id]);
    $paint = Task::factory()->state(['name' => 'Paint the fascia'])->create(['project_id' => $hall->id]);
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

it('names no person on the summary', function () {
    rpScene();

    $html = $this->actingAs(rpUser('finance-team'))->get('/work-hours/periods/2027-01-01/summary')->assertOk()->getContent();
    foreach (['Annabel', 'Zzquux', 'Bertram', 'Yyquux'] as $name) {
        expect($html)->not->toContain($name);
    }
});

it('lets every resident and officer read the summary, which names nobody, and keeps others out (#466)', function () {
    foreach (['admin-team', 'auditors', 'finance-team', 'bookkeepers', 'convenors', 'residents'] as $level) {
        $this->actingAs(rpUser($level))->get('/work-hours/periods/2027-01-01/summary')->assertOk();
    }
    $this->actingAs(rpUser('house-sitters'))->get('/work-hours/periods/2027-01-01/summary')->assertForbidden();
    // The rest of the periods stays with the officers.
    $this->actingAs(rpUser('residents'))->get('/work-hours/periods/2027-01-01')->assertForbidden();
});

it('gives 404 for a start that is not a period', function () {
    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-02-01/summary')->assertNotFound();
    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/nonsense/summary')->assertNotFound();
});

it('shows a summary that matches the overview totals, with hours per group', function () {
    $lot = Lot::factory()->create(['lot_no' => '1']);
    $home = Household::factory()->create(['lot_id' => $lot->id]);
    $ann = rpPerson('Annabel', 'Zzquux');
    Occupancy::factory()->create(['contact_id' => $ann->id, 'household_id' => $home->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $project = Project::factory()->create(['group_id' => Group::factory()->create(['name' => 'Gardens'])->id]);
    rpHours(Task::factory()->create(['project_id' => $project->id]), $ann, 6);

    $period = app(PeriodCalendar::class)->fromKey('2027-01-01');
    $rules = WorkHoursRules::forPeriod($period, app(PolicySettings::class));
    $totals = (new ObligationCalculator($rules))
        ->overview(app(PeriodFactsReader::class)->read($period, app(PeriodCalendar::class)))->totals();

    expect($totals['owed'])->toBe(20.0)->and($totals['done'])->toBe(6.0)->and($totals['short'])->toBe(14.0);

    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/summary')
        ->assertOk()
        ->assertSeeInOrder(['Hours owed', '20', 'Hours done', '6', 'Hours short', '14'])
        ->assertDontSee('To invoice')->assertDontSee('Lots short')
        ->assertSeeInOrder(['Hours done by group', 'Gardens', '6'])
        ->assertSee('Settings in force')
        ->assertSee('Dollars per hour not worked')
        ->assertSee('$25.00')
        ->assertSee('Bend Management System, printed 20 Jan 2027, 10:00 am')
        ->assertSee('data-print', false)
        ->assertDontSee('csv', false)->assertDontSee('onclick', false);
});

it('hides the invoice figures on the summary when billing is off', function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'no'], '2027-01-01');

    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/summary')
        ->assertOk()->assertDontSee('To invoice')->assertDontSee('Lots short');
});

it('gives every resident a menu entry that opens the current period\'s overview', function () {
    $this->actingAs(rpUser('residents'))->get('/')->assertSeeInOrder(['href="/work-hours/reports"', 'Period overview'], false);
    $this->get('/work-hours/periods/2027-01-01/summary')->assertOk()->assertSee('Period overview')->assertDontSee('Work-hours summary');
    $secretary = rpUser('admin-team');

    $this->actingAs($secretary)->get('/')->assertSee('href="/work-hours/reports"', false);
    $this->actingAs($secretary)->get('/work-hours/reports')->assertRedirect('/work-hours/periods/2027-01-01/summary');
    $this->actingAs(rpUser('house-sitters'))->get('/work-hours/reports')->assertForbidden();
    $this->actingAs(rpUser('house-sitters'))->get('/')->assertDontSee('href="/work-hours/reports"', false);
});

it('shows staff a task\'s entries in the period, the withdrawn ones struck through', function () {
    [$ann, $bob] = rpScene();
    $prune = Task::query()->where('name', 'Prune the trees')->sole();
    $struck = Entry::factory()->create(['task_id' => $prune->id, 'worker_contact_id' => $bob->id, 'credit_contact_id' => $ann->id, 'hours' => 4, 'work_date' => '2027-01-12']);
    $struck->withdraw('Made-up: entered twice');
    $treasurer = rpUser('finance-team');

    $this->actingAs($treasurer)->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)
        ->assertOk()
        ->assertSee('Prune the trees')
        ->assertSeeInOrder(['10 Jan 2027', 'Annabel Zzquux', '30', 'online'])
        ->assertSeeInOrder(['12 Jan 2027', 'Bertram Yyquux', 'Annabel Zzquux', '4', 'Withdrawn', 'Made-up: entered twice'])
        ->assertSee('line-through')
        ->assertDontSee('10 Dec 2026');

    $this->actingAs(rpUser('auditors'))->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)->assertOk();
    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)->assertOk();
    $this->actingAs(rpUser('residents'))->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)->assertForbidden();
});

it('shows each focus group as a header with its total and folds its teams into a roll-down card (#415)', function () {
    $land = Group::factory()->create(['name' => 'Land', 'kind' => 'focus_group']);
    $zone = Group::factory()->create(['name' => 'Conservation Zone', 'kind' => 'team', 'parent_id' => $land->id]);
    $gardens = Group::factory()->create(['name' => 'Gardens', 'kind' => 'focus_group']);
    $ann = rpPerson('Annabel', 'Zzquux');
    rpHours(Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $land->id])->id]), $ann, 2.5);
    rpHours(Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $zone->id])->id]), $ann, 4);
    rpHours(Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $gardens->id])->id]), $ann, 6);

    $html = $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/summary')->assertOk()->getContent();

    // On screen: Land's card has its total in the summary, and its own hours and its team inside the fold,
    // in whole hours: 6.5 is 7, 2.5 is 3.
    // The breakdown goes most hours first, so the team (4) comes before the group's own hours (3).
    expect($html)->toMatch('/<details[^>]*>\s*<summary[^>]*>.*?Land.*?7 h.*?<\/summary>.*?Conservation Zone.*?4.*?On the group itself.*?3.*?<\/details>/s')
        // A group with no teams has nothing to roll down: it is a header line with its total.
        ->and($html)->toMatch('/<div class="flex items-baseline[^"]*">\s*<span[^>]*>Gardens<\/span>\s*<span[^>]*>6 h<\/span>/');
    preg_match_all('/<details.*?<\/details>/s', $html, $folds);
    expect(array_filter($folds[0], fn (string $fold): bool => str_contains($fold, 'Gardens')))->toBe([]);
    // Printed: the full table, every group and team on its own row.
    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/summary')
        ->assertSeeInOrder(['hidden max-w-2xl print:block', 'Land', '3', '7', 'Land › Conservation Zone', '4'], false);
});

it('lets each big figure shrink to fit its card (#415)', function () {
    $html = $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/summary')->assertOk()->getContent();

    expect($html)->toContain('@container')->toContain('cqi');
});

it('shows a pie of the hours by focus group, each with its name, hours and share (#415)', function () {
    $land = Group::factory()->create(['name' => 'Land', 'kind' => 'focus_group']);
    $zone = Group::factory()->create(['name' => 'Conservation Zone', 'kind' => 'team', 'parent_id' => $land->id]);
    $gardens = Group::factory()->create(['name' => 'Gardens', 'kind' => 'focus_group']);
    $ann = rpPerson('Annabel', 'Zzquux');
    rpHours(Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $zone->id])->id]), $ann, 6);
    rpHours(Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $gardens->id])->id]), $ann, 2);

    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/summary')->assertOk()
        ->assertSee('aria-label="Hours done by focus group"', false)
        // The pie counts a focus group with its teams; the teams have no slice of their own.
        ->assertSeeInOrder(['<svg', '<title>Land: 6 h (75%)</title>', '<title>Gardens: 2 h (25%)</title>', '</svg>'], false)
        ->assertSeeInOrder(['Land', '6 h', '75%', 'Gardens', '2 h', '25%']);
});

it('sorts the focus group cards by their hours, most first, and shows every figure in whole hours (#415)', function () {
    $land = Group::factory()->create(['name' => 'Land', 'kind' => 'focus_group']);
    $zone = Group::factory()->create(['name' => 'Conservation Zone', 'kind' => 'team', 'parent_id' => $land->id]);
    $arts = Group::factory()->create(['name' => 'Arts', 'kind' => 'focus_group']);
    $ann = rpPerson('Annabel', 'Zzquux');
    rpHours(Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $zone->id])->id]), $ann, 6.5);
    rpHours(Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $arts->id])->id]), $ann, 2.25);

    $html = $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/summary')->assertOk()->getContent();

    // Land (6.5 h, shown as 7) comes before Arts (2.25 h, shown as 2), though Arts comes first in the tree.
    preg_match('/<div class="flex max-w-2xl flex-col gap-2 print:hidden">.*?<\/div>\s*<x-table|<div class="flex max-w-2xl flex-col gap-2 print:hidden">.*$/s', $html, $cards);
    expect($cards[0])->toMatch('/Land.*?7 h.*?Arts.*?2 h/s')
        ->and($html)->not->toContain('6.5')->not->toContain('2.25');
});

it('switches between periods from a picker that opens the chosen period\'s summary (#415)', function () {
    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/summary')->assertOk()
        ->assertSee('name="period"', false)
        ->assertSee('<option value="2027-01-01" selected>', false)
        ->assertSee('<option value="2026-07-01"', false);

    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/go?period=2026-07-01&to=summary')
        ->assertRedirect('/work-hours/periods/2026-07-01/summary');
    $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/go?period=2026-07-02&to=summary')->assertNotFound();
    $this->actingAs(rpUser('admin-team'))->get('/work-hours/reports')
        ->assertRedirect('/work-hours/periods/2027-01-01/summary');
});

it('sorts the breakdown inside a focus group card by hours, most first (#415)', function () {
    $built = Group::factory()->create(['name' => 'Built', 'kind' => 'focus_group']);
    $ann = rpPerson('Annabel', 'Zzquux');
    foreach (['Building' => 5, 'Care of Grounds' => 14, 'Fire' => 1.5] as $name => $hours) {
        $team = Group::factory()->create(['name' => $name, 'kind' => 'team', 'parent_id' => $built->id]);
        rpHours(Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $team->id])->id]), $ann, $hours);
    }
    rpHours(Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $built->id])->id]), $ann, 9);

    $html = $this->actingAs(rpUser('admin-team'))->get('/work-hours/periods/2027-01-01/summary')->assertOk()->getContent();

    preg_match('/<details class="group\/fold.*?<\/details>/s', $html, $card);
    expect($card[0])->toMatch('/Care of Grounds.*?14.*?On the group itself.*?9.*?Building.*?5.*?Fire.*?2/s');
});
