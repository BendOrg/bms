<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Tests\Support\WorkHoursRulesFixture;

// The work hours each household sees on Register's lot page (#142: moved from Register's LotPageTest).

function lphScene(): array
{
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24', 'wh.roles_owing' => 'owner,tenant,family']);
    test()->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $lot = Lot::factory()->create(['lot_no' => '19']);
    $people = [];
    $back = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 19 Back']);
    $front = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 19 Front']);
    foreach ([['Antonia', $back, 'owner'], ['Madeline', $back, 'family'], ['Orlando', $front, 'owner'], ['Maria', $front, 'family']] as [$first, $household, $role]) {
        $people[$first] = Contact::factory()->inGroup('residents')->create(['first_name' => $first, 'last_name' => 'Madeup', 'details_confirmed_at' => now()]);
        Occupancy::factory()->create(['contact_id' => $people[$first]->id, 'household_id' => $household->id, 'role' => $role, 'moved_in' => '2020-01-01', 'moved_out' => null]);
    }
    foreach (['Antonia', 'Orlando'] as $owner) {
        LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $people[$owner]->id, 'owned_from' => '2015-01-01']);
    }
    foreach ([['Antonia', 10], ['Madeline', 5], ['Orlando', 7.5]] as [$first, $hours]) {
        Entry::factory()->create([
            'worker_contact_id' => $people[$first]->id, 'credit_contact_id' => $people[$first]->id,
            'task_id' => Task::factory()->approved()->create()->id,
            'work_date' => '2027-01-12', 'hours' => $hours,
        ]);
    }

    return [$lot, $people];
}

it('shows each household its hours this period: people on their own, totals only on the other (#121)', function () {
    [$lot, $people] = lphScene();
    test()->actingAs($people['Antonia']);

    $html = $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->getContent();
    expect($html)->toContain('Jan 2027')->toContain('so far: 48 h owed, 15 h done, 33 h left');
    $back = Str::before(Str::after($html, 'Household House 19 Back'), 'Household House 19 Front');
    expect($back)->toContain('so far: 48 h owed, 15 h done, 33 h left')
        ->toContain('Antonia Madeup')->toContain('Madeline Madeup')
        ->toContain('24 h owed, 10 h done, 14 h left');
    $front = Str::after($html, 'Household House 19 Front');
    expect($front)->toContain('so far: 48 h owed, 7.5 h done, 40.5 h left')
        ->not->toContain('Maria Madeup: ')->not->toContain('Orlando Madeup: ');
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertSee('Earlier periods on My hours')->assertSee('href="/work-hours"', false);
});

it('shows no work hours with the module off (#121)', function () {
    [$lot, $people] = lphScene();
    test()->actingAs($people['Antonia']);
    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('so far:')->assertDontSee('Earlier periods on My hours');
});

it('shows no work hours line when the hours setting is missing (#121)', function () {
    $lot = Lot::factory()->create(['lot_no' => '20']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 20']);
    $owner = Contact::factory()->inGroup('residents')->create();
    Occupancy::factory()->create(['contact_id' => $owner->id, 'household_id' => $household->id, 'role' => 'owner', 'moved_in' => '2020-01-01', 'moved_out' => null]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2015-01-01']);
    // No work-contributions policy version is accepted, so every setting is missing.
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    test()->actingAs($owner);
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('so far:')->assertDontSee('Earlier periods on My hours');
});

it('shows no work hours line when the hours setting is malformed (#121)', function (string $value) {
    $lot = Lot::factory()->create(['lot_no' => '21']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'House 21']);
    $owner = Contact::factory()->inGroup('residents')->create();
    Occupancy::factory()->create(['contact_id' => $owner->id, 'household_id' => $household->id, 'role' => 'owner', 'moved_in' => '2020-01-01', 'moved_out' => null]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2015-01-01']);
    WorkHoursRulesFixture::save(['wh.hours_per_period' => $value]);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    test()->actingAs($owner);
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('so far:')->assertDontSee('Earlier periods on My hours');
})->with(['empty' => [''], 'not a number' => ['abc']]);

it('shows an owner the vacant lot share and a tenant not (#121)', function () {
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24', 'wh.roles_owing' => 'owner,tenant,family']);
    test()->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $lot = Lot::factory()->create(['lot_no' => '23']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => 'Main']);
    $victor = Contact::factory()->inGroup('residents')->create(['first_name' => 'Victor']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $victor->id, 'owned_from' => '2015-01-01']);
    $tess = Contact::factory()->inGroup('residents')->create(['first_name' => 'Tess']);
    Occupancy::factory()->create(['contact_id' => $tess->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2027-01-10', 'moved_out' => null]);

    test()->actingAs($victor);
    // Empty 1 to 9 January: 9 of 181 days of 10 h.
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Work hours, vacant lot share')->assertSee('Jan 2027 – Jun 2027, so far: 0.5 h owed, 0 h done, 0.5 h left');

    test()->actingAs($tess);
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->assertDontSee('vacant lot share');

    // A reader of the work-hours reports sees the vacant share of any lot.
    test()->actingAs(Contact::factory()->inGroup('auditors')->create());
    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()
        ->assertSee('Work hours, vacant lot share')->assertSee('so far: 0.5 h owed, 0 h done, 0.5 h left');
});

/** How many times the request read a period's facts: the facts reader queries wh_exemptions once per read. */
function lphFactsReads(Closure $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    $reads = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'from `wh_exemptions`'))->count();
    DB::disableQueryLog();

    return $reads;
}

it('reads no work hours for a viewer who could see none on the lot (#121)', function (string $group, ?string $role) {
    [$lot] = lphScene();
    $viewer = Contact::factory()->inGroup($group)->create();
    if ($role !== null) {
        Occupancy::factory()->create(['contact_id' => $viewer->id, 'household_id' => Household::query()->where('lot_id', $lot->id)->value('id'), 'role' => $role, 'moved_in' => '2027-01-05', 'expected_until' => '2027-02-05']);
    }
    test()->actingAs($viewer);

    $reads = lphFactsReads(fn () => $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()
        ->assertDontSee('>Work hours</dt>', false)->assertDontSee('so far:'));
    expect($reads)->toBe(0);
})->with([
    'an officer without the reports' => ['convenors', null],
    'a house-sitter on the lot' => ['house-sitters', 'house_sitter'],
]);

it('reads the work hours once for a viewer who sees them (#121)', function () {
    [$lot, $people] = lphScene();
    test()->actingAs($people['Madeline']);

    $reads = lphFactsReads(fn () => $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->assertSee('>Work hours</dt>', false));
    expect($reads)->toBe(1);
});
