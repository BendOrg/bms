<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

// Hours worked by or credited to an organisation would count for nobody, so it is never offered or accepted.

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    RulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function ohOrganisation(): Contact
{
    return Contact::factory()->organisation('Made-up Bench Trust')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);
}

function ohLine(Task $task, array $over = []): array
{
    return $over + ['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '2', 'note' => 'Made-up weeding'];
}

it('leaves organisations out of the worker and counts-for lists for staff', function () {
    $staff = Contact::factory()->level(AccessLevel::Secretary)->create();
    ohOrganisation();

    $this->actingAs($staff)->get('/work-hours/record')->assertOk()->assertDontSee('Made-up Bench Trust');
});

it('refuses hours worked by an organisation', function () {
    $staff = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $task = Task::factory()->approved()->create();

    $this->actingAs($staff)->post('/work-hours/record', ohLine($task, ['worker_contact_id' => ohOrganisation()->id]))
        ->assertSessionHasErrors(['worker_contact_id' => 'An organisation cannot work hours. Pick the person who did the work.']);
    expect(Entry::query()->count())->toBe(0);
});

it('refuses hours credited to an organisation, for staff and for a housemate', function () {
    $staff = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $task = Task::factory()->approved()->create();
    $organisation = ohOrganisation();

    $this->actingAs($staff)->post('/work-hours/record', ohLine($task, ['credit_contact_id' => $organisation->id]))
        ->assertSessionHasErrors(['credit_contact_id' => 'Hours cannot count for an organisation. Pick a person.']);

    // An organisation already recorded as living somewhere is not a housemate to count hours for.
    $neighbour = Contact::factory()->level(AccessLevel::Neighbour)->create(['details_confirmed_at' => now()]);
    $household = Household::factory()->create();
    foreach ([$neighbour, $organisation] as $who) {
        Occupancy::factory()->create(['contact_id' => $who->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    }
    $this->actingAs($neighbour)->get('/work-hours/record')->assertOk()->assertDontSee('Made-up Bench Trust');
    $this->actingAs($neighbour)->post('/work-hours/record', ohLine($task, ['credit_contact_id' => $organisation->id]))
        ->assertSessionHasErrors('credit_contact_id');

    expect(Entry::query()->count())->toBe(0);
});

it('refuses a paper sheet or an exemption for an organisation and leaves it off their lists', function () {
    $staff = Contact::factory()->level(AccessLevel::Secretary)->create();
    $organisation = ohOrganisation();

    $this->actingAs($staff)->get('/work-hours/paper')->assertOk()->assertDontSee('Made-up Bench Trust');
    $this->actingAs($staff)->get('/work-hours/exemptions')->assertOk()->assertDontSee('Made-up Bench Trust');
    $this->actingAs($staff)->get('/work-hours/paper/print')->assertOk()->assertDontSee('Made-up Bench Trust');

    $this->actingAs($staff)->post('/work-hours/paper', ['contact_id' => $organisation->id, 'received_date' => '2027-01-19', 'hours_on_sheet' => '3'])
        ->assertSessionHasErrors(['contact_id' => 'A paper sheet belongs to a person, not an organisation.']);
    $this->actingAs($staff)->post('/work-hours/exemptions', ['contact_id' => $organisation->id, 'from' => '2027-01-01', 'to' => '', 'share' => '0.5', 'decision_ref' => 'CC 3 Mar 2027'])
        ->assertSessionHasErrors(['contact_id' => 'An organisation owes no hours, so it cannot be exempt. Pick a person.']);

    expect(PaperSheet::query()->count())->toBe(0)->and(Exemption::query()->count())->toBe(0);
});
