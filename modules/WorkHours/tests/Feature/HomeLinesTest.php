<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Groups\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

// What work hours adds to the home page (#396): its tiles, the viewer's hours left, and the jobs waiting for their roles.

beforeEach(function () {
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function wdhRules(array $overrides = []): void
{
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24'] + $overrides);
}

function wdhHousehold(string $label = 'House 1'): Household
{
    return Household::factory()->create(['lot_id' => Lot::factory()->create()->id, 'label' => $label]);
}

/** A resident living in the household as a tenant (a new household unless given). */
function wdhTenant(?Household $household = null, ?Contact $person = null): Contact
{
    $person ??= Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    Occupancy::factory()->create([
        'contact_id' => $person->id, 'household_id' => ($household ?? wdhHousehold())->id, 'role' => 'tenant', 'moved_in' => '2020-01-01',
    ]);

    return $person;
}

function wdhHours(Contact $person, float $hours): void
{
    Entry::factory()->create([
        'worker_contact_id' => $person->id, 'credit_contact_id' => $person->id,
        'task_id' => Task::factory()->approved()->create()->id, 'work_date' => '2027-01-12', 'hours' => $hours,
    ]);
}

function wdhUnapproved(Project $project, string $name): Task
{
    return Task::factory()->create(['project_id' => $project->id, 'name' => $name, 'approved_by' => null, 'approved_at' => null]);
}

function wdhClaimed(Group $group, Contact $taker): BoardJob
{
    $project = Project::factory()->create(['group_id' => $group->id]);

    return BoardJob::factory()->create([
        'task_id' => Task::factory()->board()->create(['project_id' => $project->id])->id,
        'state' => JobState::Claimed, 'taken_by_contact_id' => $taker->id,
    ]);
}

it('shows hours left of owed and the due date, matching My hours', function (string $offset, string $household) {
    wdhRules(['wh.household_offset' => $offset]);
    $home = wdhHousehold('House 1');
    $viewer = wdhTenant($home);
    $partner = wdhTenant($home);
    wdhHours($viewer, 6);
    wdhHours($partner, 30);

    $this->actingAs($viewer)->get('/work-hours')->assertOk()
        ->assertSee('6 of 24')
        ->assertSee('18 hours to go')
        ->assertSeeInOrder(['House 1', 'total', '48 h', '36 h', $household.' h']);

    $this->actingAs($viewer)->get('/')->assertOk()
        ->assertSeeHtmlInOrder(['My details', 'href="/work-hours"', 'Hours left this period', '18 h left of 24 h · due 30 June', 'House 1: '.$household.' h left of 48 h']);
})->with([
    'shared hours' => ['yes', '12'],
    'own hours' => ['no', '18'],
]);

it('shows "No hours owed this period" to someone exempt', function () {
    wdhRules();
    $viewer = wdhTenant();
    Exemption::factory()->create(['contact_id' => $viewer->id, 'from_date' => '2020-01-01', 'share' => 1]);

    $this->actingAs($viewer)->get('/work-hours')->assertOk()->assertSee('No hours owed this period.');
    $this->actingAs($viewer)->get('/')->assertOk()
        ->assertSee('No hours owed this period')
        ->assertDontSee('h left of 24 h');
});

it('hides the hours block and still loads when no period is minted or a setting is missing', function (?array $rules) {
    if ($rules !== null) {
        WorkHoursRulesFixture::save($rules[0], $rules[1]);
    }
    $viewer = wdhTenant();

    $this->actingAs($viewer)->get('/')->assertOk()
        ->assertSee('Good morning')
        ->assertDontSee('Hours left this period')
        ->assertSee('Record time')
        ->assertSee('Jobs anyone can take');
})->with([
    'no work-hours version at all' => [null],
    'the first version starts after today' => [[['wh.hours_per_period' => '24'], '2027-07-01']],
    'a malformed setting' => [[['wh.hours_per_period' => 'abc'], '2016-07-01']],
]);

it('puts Record time first, with the job board count', function () {
    wdhRules();
    $viewer = wdhTenant();
    BoardJob::factory()->create();

    $this->actingAs($viewer)->get('/')->assertOk()
        ->assertSeeHtmlInOrder([
            'href="/work-hours/record"', 'Record time', 'Add hours you did',
            'href="/work-hours/board"', 'Job board', '1 job open',
            'href="/work-hours/tasks"', 'Task lists', 'Every group’s tasks',
            'href="/me"', 'My details',
        ])
        ->assertDontSee('href="/work-hours/paper"', false);

    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create(['details_confirmed_at' => now()]))->get('/')->assertOk()
        ->assertSeeHtmlInOrder(['Record time', 'href="/work-hours/paper"', 'Paper sheets', 'Log and enter sheets', 'My details']);
});

it('gives a leaving user the hours block and no work-hours tiles', function () {
    wdhRules();
    $former = wdhTenant(person: Contact::factory()->leavingUser()->create());
    BoardJob::factory()->create();

    $this->actingAs($former)->get('/')->assertOk()
        ->assertSee('24 h left of 24 h · due 30 June')
        ->assertSee('My details')
        ->assertDontSee('Record time')
        ->assertDontSee('Job board')
        ->assertDontSee('Task lists')
        ->assertDontSee('Paper sheets');
});

it('lists tasks to approve per group, as the Task lists page does', function () {
    wdhRules();
    $land = GroupsFixture::focusGroup('Land');
    $social = GroupsFixture::focusGroup('Social');
    $landProject = Project::factory()->create(['group_id' => $land->id]);
    wdhUnapproved($landProject, 'Made-up fence task');
    wdhUnapproved($landProject, 'Made-up mulch task');
    Task::factory()->approved()->create(['project_id' => $landProject->id]);
    wdhUnapproved(Project::factory()->create(['group_id' => $social->id]), 'Made-up picnic task');
    $woundUp = Group::factory()->create(['name' => 'Made-up wound-up group']);
    wdhUnapproved(Project::factory()->create(['group_id' => $woundUp->id]), 'Made-up leftover task');
    $woundUp->withdraw('Made-up: group wound up');
    $convenor = GroupsFixture::convenor($land);
    $treasurer = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);

    // The page lists every group's open projects; only its Not yet approved section is the convenor's.
    $this->actingAs($convenor)->get('/work-hours/tasks')->assertOk()
        ->assertSee('Not yet approved')->assertDontSee('Made-up leftover task');
    $this->actingAs($convenor)->get('/')->assertOk()
        ->assertSeeHtmlInOrder(['href="/work-hours/tasks"', 'Land · tasks to approve', '>2<'])
        ->assertDontSee('Social · tasks to approve')
        ->assertDontSee('Made-up wound-up group · tasks to approve');

    $this->actingAs($treasurer)->get('/work-hours/tasks')->assertOk()
        ->assertSee('Made-up fence task')->assertSee('Made-up picnic task')->assertSee('Made-up leftover task');
    $this->actingAs($treasurer)->get('/')->assertOk()
        ->assertSeeHtmlInOrder(['Land · tasks to approve', '>2<'])
        ->assertSeeHtmlInOrder(['Made-up wound-up group · tasks to approve', '>1<'])
        ->assertSeeHtmlInOrder(['Social · tasks to approve', '>1<']);

    $this->actingAs(GroupsFixture::resident())->get('/')->assertOk()
        ->assertDontSee('tasks to approve')
        ->assertDontSee('For your groups and roles');
});

it('lists tasks to approve in tree order, as the join requests are', function () {
    wdhRules();
    $built = GroupsFixture::focusGroup('Built Environment');
    $land = GroupsFixture::focusGroup('Land');
    // Added out of order, and a committee team, which the tree puts first though its label sorts after Built Environment.
    foreach ([$land, GroupsFixture::team('Technical', $built), $built, GroupsFixture::team('Finance Team', GroupsFixture::committee())] as $group) {
        wdhUnapproved(Project::factory()->create(['group_id' => $group->id]), 'Made-up task');
    }
    $treasurer = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);

    $this->actingAs($treasurer)->get('/')->assertOk()
        ->assertSeeInOrder(['Finance Team · tasks to approve', 'Built Environment · tasks to approve', 'Technical · tasks to approve', 'Land · tasks to approve']);
});

it('lists paper sheets to enter and claimed board jobs to check, to those who may', function () {
    wdhRules();
    PaperSheet::factory()->create();
    PaperSheet::factory()->create(['status' => 'entered']);
    PaperSheet::factory()->create()->withdraw('Made-up: logged twice');
    $land = GroupsFixture::focusGroup('Land');
    $convenor = GroupsFixture::convenor($land);
    $taker = GroupsFixture::member($land);
    wdhClaimed($land, $taker);
    wdhClaimed($land, GroupsFixture::member($land));
    wdhClaimed(GroupsFixture::focusGroup('Social'), GroupsFixture::resident());
    BoardJob::factory()->create(['state' => JobState::Taken, 'taken_by_contact_id' => $taker->id]);
    $bookkeeper = Contact::factory()->inGroup('bookkeepers')->create(['details_confirmed_at' => now()]);

    $this->actingAs($bookkeeper)->get('/')->assertOk()
        ->assertSeeHtmlInOrder(['href="/work-hours/paper"', 'Paper sheets to enter', '>1<']);

    $this->actingAs($convenor)->get('/')->assertOk()
        ->assertSeeHtmlInOrder(['href="/work-hours/board"', 'Board jobs to check', '>2<'])
        ->assertDontSee('Paper sheets to enter');

    // A member may check another member's job, never their own.
    $this->actingAs($taker)->get('/')->assertOk()->assertSeeHtmlInOrder(['Board jobs to check', '>1<']);
    $this->actingAs(GroupsFixture::resident())->get('/')->assertOk()
        ->assertDontSee('Board jobs to check')
        ->assertDontSee('Paper sheets to enter');
});

it('shows nothing from work hours when the module is switched off', function () {
    wdhRules();
    $land = GroupsFixture::focusGroup('Land');
    wdhUnapproved(Project::factory()->create(['group_id' => $land->id]), 'Made-up fence task');
    wdhClaimed($land, GroupsFixture::member($land));
    PaperSheet::factory()->create();
    $treasurer = wdhTenant(person: Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]));
    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');

    $this->actingAs($treasurer)->get('/')->assertOk()
        ->assertSee('My details')
        ->assertDontSee('Record time')
        ->assertDontSee('Hours left this period')
        ->assertDontSee('tasks to approve')
        ->assertDontSee('Paper sheets to enter')
        ->assertDontSee('Board jobs to check');
});
