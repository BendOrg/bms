<?php

use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Task;

/*
| The log-in page, the home page and each module's main page opened in a real browser (Playwright), each checked
| with axe for accessibility problems (#244, #225). The pages are seen by the seeded log-ins (one per starter group,
| `<group-key>@example.test`) on top of the default seed. They run on their own: `pest --testsuite=Browser`, never
| in the plain `pest` run. All data is made up.
*/

beforeEach(function () {
    Mail::fake();
    config(['bms.seed_password' => 'made-up-seed-pass']);
    $this->seed(DatabaseSeeder::class);
});

function smokeLogIn(string $groupKey): void
{
    test()->actingAs(Contact::query()->where('email', "{$groupKey}@example.test")->firstOrFail());
}

it('opens the log-in page without accessibility problems', function () {
    visit('/login')
        ->assertSee('Log in')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(3);
});

it('opens the home page without accessibility problems', function () {
    smokeLogIn('residents');

    visit('/')
        ->assertSee('Welcome to Bend BMS')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(3);
});

it('opens the policies, the core module\'s main page, without accessibility problems', function () {
    smokeLogIn('auditors');

    visit('/policies')
        ->assertSee('Work Contributions')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(3);
});

it('opens the register overview without accessibility problems', function () {
    $lot = Lot::factory()->create(['lot_no' => 'L1']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '1']);
    $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Resident']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => Contact::factory()->create(['first_name' => 'Owner', 'last_name' => 'Made-up'])->id]);
    smokeLogIn('admin-team');

    visit('/register')
        ->assertSee('Made-up')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(3);
});

it('opens my work hours, the work-hours module\'s main page, without accessibility problems', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    smokeLogIn('residents');

    visit('/work-hours')
        ->assertSee('My hours')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(3);
});

it('opens the recording-time page without accessibility problems', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    Task::factory()->approved()->create(['name' => 'Made-up weeding task']);
    smokeLogIn('residents');

    visit('/work-hours/record')
        ->assertSee('Record time')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(3);
});
