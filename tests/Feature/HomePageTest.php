<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Policies\PolicyDrafts;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Groups\Members\Memberships;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\RemovalFixture;
use Tests\Support\WorkHoursRulesFixture;

// The home page as a whole, with every module's lines on it (#396). Each module's own lines are tested in its suite.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00', 'Australia/Sydney'));
});

it('stays under the query ceiling for a viewer who sees every line', function () {
    Mail::fake();
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24']);

    // A tree the size of Bend's: the committee, five focus groups and nine teams.
    $focus = array_map(fn (string $name) => GroupsFixture::focusGroup($name), ['Land', 'Social', 'Built Environment', 'Water', 'Food']);
    $groups = [GroupsFixture::committee(), ...$focus,
        GroupsFixture::team('Finance Team', GroupsFixture::committee()), GroupsFixture::team('Energy Resilience', GroupsFixture::committee()),
        GroupsFixture::team('Orchard', $focus[0]), GroupsFixture::team('Neighbourhood House', $focus[1]),
        GroupsFixture::team('Technical', $focus[2]), GroupsFixture::team('Greywater', $focus[2]), GroupsFixture::team('Fire systems', $focus[2]),
        GroupsFixture::team('Dams', $focus[3]), GroupsFixture::team('Market garden', $focus[4]),
    ];
    expect($groups)->toHaveCount(15);
    $land = $focus[0];

    // Two policy drafts by someone else, and two removal requests waiting.
    $author = Contact::factory()->inGroup('finance-team')->create();
    app(PolicyDrafts::class)->draft(
        app(PolicyRegistry::class)->row('bms-application'),
        ['adopted_on' => '2027-01-10', 'adopted_by' => 'CC', 'in_effect_from' => '2027-02-01', 'note' => 'Decision 1'],
        ['core.groups_not_leaving' => '', 'core.leaving_grace_days' => '7', 'core.leaving_user_months' => '6', 'core.roll_keep_years' => '', 'register.declared_stays_count' => 'at_once', 'register.stay_max_months' => '6'],
        null,
        $author,
    );
    $second = new PolicyVersion;
    $second->policy_id = app(PolicyRegistry::class)->row('work-contributions')->id;
    $second->number = 2;
    $second->status = PolicyVersion::DRAFT;
    $second->adopted_on = '2027-01-10';
    $second->adopted_by = 'CC';
    $second->in_effect_from = '2027-07-01';
    $second->note = 'Decision 2';
    $second->created_by = $author->id;
    $second->save();
    RemovalFixture::request(RemovalFixture::person('a@example.test'), RemovalRequest::ASKED);
    RemovalFixture::request(RemovalFixture::person('b@example.test'), RemovalRequest::ASKED);

    // Join requests in three groups.
    foreach ([$land, $focus[1], $groups[8]] as $group) {
        app(Memberships::class)->ask(GroupsFixture::resident(), $group);
        app(Memberships::class)->ask(GroupsFixture::resident(), $group);
    }

    // Three final accounts open.
    foreach (range(1, 3) as $n) {
        $occupancy = Occupancy::factory()->create([
            'contact_id' => Contact::factory()->create()->id, 'household_id' => Household::factory()->create(['label' => "Former house {$n}"])->id,
            'moved_in' => '2020-01-01', 'moved_out' => '2026-10-31',
        ]);
        $account = new FinalAccount;
        $account->occupancy_id = $occupancy->id;
        $account->raised_on = '2026-11-01';
        $account->save();
    }

    // Twenty tasks to approve across five groups, ten claimed board jobs across five groups, three paper sheets.
    foreach ([$land, $focus[1], $focus[2], $groups[8], $groups[10]] as $group) {
        $project = Project::factory()->create(['group_id' => $group->id]);
        Task::factory()->count(4)->create(['project_id' => $project->id, 'approved_by' => null, 'approved_at' => null]);
        foreach (range(1, 2) as $n) {
            BoardJob::factory()->create([
                'task_id' => Task::factory()->board()->create(['project_id' => $project->id])->id,
                'state' => JobState::Claimed, 'taken_by_contact_id' => GroupsFixture::member($group)->id,
            ]);
        }
    }
    PaperSheet::factory()->count(3)->create();

    // Someone in every group but the read-only auditors holds every ability the starters give; they live in a
    // household, so the hours block shows their household's hours too.
    $viewer = Contact::factory()->inGroup(...StarterGroups::TAKING_PART)->create(['details_confirmed_at' => now()]);
    $home = Household::factory()->create(['lot_id' => Lot::factory()->create()->id, 'label' => 'House 1']);
    foreach ([$viewer, Contact::factory()->create()] as $person) {
        Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $home->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    }

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $this->actingAs($viewer)->get('/')->assertOk()
        ->assertSeeHtmlInOrder(['Policy drafts to review', '>2<'])
        ->assertSeeHtmlInOrder(['Removal requests to prepare or confirm', '>2<'])
        ->assertSeeHtmlInOrder(['Land · join requests', '>2<'])
        ->assertSeeHtmlInOrder(['Final accounts to mark done', '>3<'])
        ->assertSeeHtmlInOrder(['Land · tasks to approve', '>4<'])
        ->assertSeeHtmlInOrder(['Paper sheets to enter', '>3<'])
        ->assertSeeHtmlInOrder(['Board jobs to check', '>10<'])
        ->assertSee('House 1: 48 h left of 48 h');

    // Measured: 62 queries (the period's first read mints it, five of them), with one per kind of line, not per
    // group, task or job: this viewer manages every group. The ceiling is that plus 15.
    expect($queries)->toBeLessThanOrEqual(77);
});

it('shows a hand-set leaving user their hours and My details, and nothing their roles once held', function () {
    Mail::fake();
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24']);
    $land = GroupsFixture::focusGroup('Land');
    $pat = GroupsFixture::convenor($land);
    Occupancy::factory()->create([
        'contact_id' => $pat->id, 'household_id' => Household::factory()->create(['lot_id' => Lot::factory()->create()->id])->id,
        'role' => 'tenant', 'moved_in' => '2020-01-01',
    ]);
    app(Memberships::class)->ask(GroupsFixture::resident(), $land);
    app(Memberships::class)->ask($pat, GroupsFixture::focusGroup('Social'));
    Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $land->id])->id, 'approved_by' => null, 'approved_at' => null]);

    $this->actingAs($pat)->get('/')->assertOk()
        ->assertSee('Land · join requests')
        ->assertSee('Land · tasks to approve')
        ->assertSee('Your request to join Social is waiting.');

    // A system admin sets the log-in to Leaving user by hand: the memberships and access groups stay.
    $pat->login = LoginKind::LeavingUser;
    $pat->save();

    $this->actingAs($pat->fresh())->get('/')->assertOk()
        ->assertSee('24 h left of 24 h')
        ->assertSee('My details')
        ->assertDontSee('For your groups and roles')
        ->assertDontSee('join requests')
        ->assertDontSee('tasks to approve')
        ->assertDontSee('Your request to join')
        ->assertSee('Nothing to do right now.');
});

it('shows the card of the work hours with nothing to do when only the hours fill it, and leaves it out with work hours off', function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $resident = Contact::factory()->inGroup('residents')->create(['first_name' => 'Zebedee', 'details_confirmed_at' => now()]);

    $this->actingAs($resident)->get('/')->assertOk()
        ->assertSeeHtml('>Your work hours</h2>')
        ->assertDontSeeHtml('>You</h2>')
        ->assertSeeInOrder(['Your work hours', 'Hours left this period', 'To do', 'Nothing to do right now.']);

    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');
    $this->actingAs($resident)->get('/')->assertOk()
        ->assertSee('Good morning, Zebedee')
        ->assertSee('My details')
        ->assertDontSee('Your work hours')
        ->assertDontSeeHtml('>To do</h2>')
        ->assertDontSee('Nothing to do right now.');
});

it('loads for every starter log-in with every module on and with work hours off', function (string $key, bool $workHours) {
    Mail::fake();
    $person = Contact::factory()->inGroup($key)->create(['details_confirmed_at' => now()]);
    if (! $workHours) {
        app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');
    }

    $this->actingAs($person)->get('/')->assertOk()->assertSee('My details');
})->with(function () {
    foreach ([...StarterGroups::TAKING_PART, StarterGroups::AUDITORS] as $key) {
        yield "{$key} with every module on" => [$key, true];
        yield "{$key} with work hours off" => [$key, false];
    }
});
