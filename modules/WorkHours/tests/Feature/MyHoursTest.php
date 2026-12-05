<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\PolicySetting;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Person;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    RulesFixture::save(['wh.hours_per_period' => '24']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: User, 1: Person} */
function mhTenant(array $person = [], string $since = '2020-01-01'): array
{
    $user = User::factory()->level(AccessLevel::Neighbour)->create();
    $record = Person::factory()->create($person + ['user_id' => $user->id, 'email' => $user->email, 'details_confirmed_at' => now(), 'birth_date' => '1980-01-01']);
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    Occupancy::factory()->create(['person_id' => $record->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => $since]);

    return [$user, $record];
}

function mhEntry(Person $credit, float $hours, array $attributes = [], ?Task $task = null): Entry
{
    return Entry::factory()->create($attributes + [
        'worker_person_id' => $credit->id, 'credit_person_id' => $credit->id,
        'task_id' => ($task ?? Task::factory()->approved()->create())->id,
        'work_date' => '2027-01-12', 'hours' => $hours,
    ]);
}

it('shows done of owed with the hours left', function () {
    [$user, $person] = mhTenant();
    mhEntry($person, 6);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('6 of 24')
        ->assertSee('18 hours to go');
});

it('explains a part-period figure in the notes', function () {
    [$user] = mhTenant(['birth_date' => '2009-03-01']);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('Turns 18 on 1 Mar 2027');
});

it('lists entries credited to the person by someone else, and not another neighbour\'s', function () {
    [$user, $person] = mhTenant();
    [, $other] = mhTenant();
    $typist = User::factory()->create(['name' => 'Tina Typist']);
    mhEntry($person, 3, ['worker_person_id' => $other->id, 'entered_by' => $typist->id, 'note' => 'Helped with the mulch']);
    mhEntry($other, 4, ['note' => 'Neighbour only note']);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('Helped with the mulch')
        ->assertSee('recorded by Tina Typist')
        ->assertDontSee('Neighbour only note')
        ->assertSee('3 of 24');
});

it('shows who an entry is for when the person worked for someone else', function () {
    [$user, $person] = mhTenant();
    [, $other] = mhTenant(['first_name' => 'Zelda', 'last_name' => 'Madeup']);
    mhEntry($other, 2, ['worker_person_id' => $person->id, 'entered_by' => $user->id]);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('for Zelda Madeup')
        ->assertDontSee('recorded by');
});

it('strikes a withdrawn entry through with its reason and does not count it', function () {
    [$user, $person] = mhTenant();
    mhEntry($person, 5);
    mhEntry($person, 7, ['note' => 'Typed twice'])->withdraw('Entered twice');

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('5 of 24')
        ->assertSee('Entered twice')
        ->assertSee('line-through', false);
});

it('marks an entry on a declined task with the convenor\'s note and does not count it', function () {
    [$user, $person] = mhTenant();
    $task = Task::factory()->declined()->create(['note' => 'Not a group job']);
    mhEntry($person, 2, [], $task);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('0 of 24')
        ->assertSee('Task declined')
        ->assertSee('Not a group job');
});

it('escapes text from entries', function () {
    [$user, $person] = mhTenant();
    mhEntry($person, 1, ['note' => '<script>alert(1)</script>']);

    $this->actingAs($user)->get('/work-hours')
        ->assertDontSee('<script>alert(1)</script>', false);
});

it('shows an earlier period and refuses a date that starts no period', function () {
    [$user, $person] = mhTenant();
    mhEntry($person, 4, ['work_date' => '2026-09-01']);

    $this->actingAs($user)->get('/work-hours?period=2026-07-01')
        ->assertOk()
        ->assertSee('4 of 24');
    $this->actingAs($user)->get('/work-hours?period=2026-08-01')->assertNotFound();
    $this->actingAs($user)->get('/work-hours?period=nonsense')->assertNotFound();
});

it('nudges towards the job board when switched on, hours are left and jobs are open', function () {
    RulesFixture::save(['wh.board_nudge' => 'yes'], '2026-12-01');
    [$user] = mhTenant();
    BoardJob::factory()->create(['est_hours' => 2]);
    BoardJob::factory()->create(['est_hours' => 1.5]);
    BoardJob::factory()->create(['state' => 'taken', 'est_hours' => 9]);

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('2 jobs on the job board, about 3.5 hours. Have a look if any suit you.');
});

it('does not nudge when switched off or when nothing is left', function () {
    [$user, $person] = mhTenant();
    BoardJob::factory()->create(['est_hours' => 2]);

    $this->actingAs($user)->get('/work-hours')->assertOk()->assertDontSee('job board');

    RulesFixture::save(['wh.board_nudge' => 'yes'], '2026-12-01');
    mhEntry($person, 24);
    $this->actingAs($user)->get('/work-hours')->assertOk()->assertDontSee('job board');
});

it('tells a log-in with no person that there is nothing to show', function () {
    $user = User::factory()->level(AccessLevel::Neighbour)->create();

    $this->actingAs($user)->get('/work-hours')
        ->assertOk()
        ->assertSee('Your log-in is not linked to a person in the register, so there are no work hours to show.');
});

it('stops with a 503 naming the setting when hours per period is missing', function () {
    PolicySetting::query()->where('setting_key', 'wh.hours_per_period')->get()->each->withdraw('Test');
    [$user] = mhTenant();

    $this->actingAs($user)->get('/work-hours')
        ->assertStatus(503)
        ->assertSee('wh.hours_per_period');
});

it('needs a log-in', function () {
    $this->get('/work-hours')->assertRedirect();
});
