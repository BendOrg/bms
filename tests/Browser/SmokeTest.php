<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Task;
use Tests\Support\WorkHoursRulesFixture;

/*
| A few pages opened in a real browser (Playwright), each checked with axe for accessibility problems (#244).
| They run on their own: `pest --testsuite=Browser`, never in the plain `pest` run. All data is made up.
*/

it('opens the log-in page without accessibility problems', function () {
    visit('/login')
        ->assertSee('Log in')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(3);
});

it('opens the recording-time page without accessibility problems', function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    Task::factory()->approved()->create(['name' => 'Made-up weeding task']);
    $this->actingAs(Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]));

    visit('/work-hours/record')
        ->assertSee('Record time')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(3);
});

it('opens the register overview without accessibility problems', function () {
    $lot = Lot::factory()->create(['lot_no' => 'L1']);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '1']);
    $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Resident']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => Contact::factory()->create(['first_name' => 'Owner', 'last_name' => 'Made-up'])->id]);
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]));

    visit('/register')
        ->assertSee('Made-up')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(3);
});
