<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Mail\PasswordLink;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Mail\TaskDeclined;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    RulesFixture::save(['wh.hours_per_period' => '24']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** An adult tenant on a lot of their own. */
function caTenant(array $attributes = [], AccessLevel $level = AccessLevel::Neighbour): Contact
{
    $contact = Contact::factory()->level($level)->create($attributes + ['details_confirmed_at' => now(), 'birth_date' => '1980-01-01']);
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    Occupancy::factory()->create(['contact_id' => $contact->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    return $contact;
}

/** A tenant with no email and no log-in, looked after by a carer who lives off Bend. */
function caLookedAfter(): array
{
    $carer = Contact::factory()->level(AccessLevel::Neighbour)->create(['first_name' => 'Carla', 'last_name' => 'Carer']);
    $tenant = caTenant(['first_name' => 'Terry', 'last_name' => 'Tenant', 'email' => null], AccessLevel::None);
    $link = CarerLink::factory()->create(['contact_id' => $tenant->id, 'carer_contact_id' => $carer->id, 'from' => '2020-01-01']);

    return [$carer, $tenant, $link];
}

function caEntry(Contact $credit, float $hours, array $attributes = []): Entry
{
    return Entry::factory()->create($attributes + [
        'worker_contact_id' => $credit->id, 'credit_contact_id' => $credit->id,
        'task_id' => Task::factory()->approved()->create()->id,
        'work_date' => '2027-01-12', 'hours' => $hours,
    ]);
}

it('shows a carer the hours of the person they look after', function () {
    [$carer, $tenant] = caLookedAfter();
    caEntry($tenant, 5, ['worker_contact_id' => $carer->id, 'entered_by' => $carer->id, 'note' => 'Made-up weeding for Terry']);
    caEntry($carer, 2, ['note' => 'Made-up own hours']);

    $this->actingAs($carer)->get("/work-hours?person={$tenant->id}")
        ->assertOk()
        ->assertSee('Terry Tenant’s hours')
        ->assertSee('5 of 24')
        ->assertSee('19 hours to go')
        ->assertSee('Made-up weeding for Terry')
        ->assertDontSee('Made-up own hours');
});

it('offers a switch between one\'s own hours and each person one looks after', function () {
    [$carer, $tenant] = caLookedAfter();

    $this->actingAs($carer)->get('/work-hours')
        ->assertOk()
        ->assertSee('My hours')
        ->assertSee("/work-hours?person={$tenant->id}", false)
        ->assertSee('Terry Tenant');

    // Moving between periods keeps to the same person.
    $this->actingAs($carer)->get("/work-hours?person={$tenant->id}")
        ->assertOk()
        ->assertSee("/work-hours?person={$tenant->id}&amp;period=", false);
});

it('shows no switch to someone who looks after nobody', function () {
    $neighbour = caTenant();

    $this->actingAs($neighbour)->get('/work-hours')->assertOk()->assertDontSee('aria-label="Whose hours"', false);
});

it('refuses another person\'s hours to someone who is not their carer', function () {
    [, $tenant] = caLookedAfter();
    $stranger = caTenant();

    $this->actingAs($stranger)->get("/work-hours?person={$tenant->id}")->assertForbidden();
    $this->actingAs($stranger)->get('/work-hours?person=999999')->assertForbidden();
});

it('refuses the hours once the carer link has ended or was withdrawn', function (string $how) {
    [$carer, $tenant, $link] = caLookedAfter();
    if ($how === 'ended') {
        $link->to = '2027-01-19';
        $link->save();
    } else {
        $link->withdraw('Made-up mistake');
    }

    $this->actingAs($carer)->get("/work-hours?person={$tenant->id}")->assertForbidden();
    $this->actingAs($carer)->get('/work-hours')->assertOk()->assertDontSee("person={$tenant->id}", false);
})->with(['ended', 'withdrawn']);

it('lets a former resident see only their own hours', function () {
    [$carer, $tenant] = caLookedAfter();
    $carer->access_level = AccessLevel::FormerResident;
    $carer->save();

    $this->actingAs($carer)->get("/work-hours?person={$tenant->id}")->assertForbidden();
    $this->actingAs($carer)->get("/work-hours?person={$carer->id}")->assertOk();
    $this->actingAs($carer)->get('/work-hours')->assertOk()->assertDontSee("person={$tenant->id}", false);
});

it('offers the person one looks after on the record form', function () {
    [$carer] = caLookedAfter();

    $this->actingAs($carer)->get('/work-hours/record')->assertOk()->assertSee('Terry Tenant');
});

it('mails a declined task to both carers of a child with no email, and says whose hours they were', function () {
    Mail::fake();
    $project = Project::factory()->create();
    $convenor = caTenant();
    GroupMembership::factory()->create(['contact_id' => $convenor->id, 'group_id' => $project->group_id, 'group_role' => 'convenor']);
    $mum = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $dad = Contact::factory()->withoutLogin()->create();
    $child = Contact::factory()->child($mum)->create(['first_name' => 'Kiki', 'last_name' => 'Kid']);
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $dad->id, 'from' => '2020-01-01']);
    $task = Task::factory()->create(['project_id' => $project->id, 'added_by' => $mum->id, 'approved_by' => null, 'approved_at' => null]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $child->id, 'credit_contact_id' => $child->id, 'work_date' => '2027-01-12']);

    $this->actingAs($convenor)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();

    Mail::assertSent(TaskDeclined::class, 2);
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($mum->email));
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($dad->email));

    $html = (new TaskDeclined($task->fresh(), $child))->render();
    expect($html)->toContain('Kiki Kid')->toContain('/work-hours?person='.$child->id);
});

it('sends log-in mails to the contact\'s own address, never to their carers', function () {
    Mail::fake();
    $carer = Contact::factory()->level(AccessLevel::Neighbour)->create(['email' => 'made-up-carer@example.test']);
    $teen = Contact::factory()->withoutLogin()->caredForBy($carer)->create(['email' => 'made-up-teen@example.test', 'birth_date' => '2010-01-01']);
    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();

    $this->actingAs($secretary)->patch("/contacts/{$teen->id}/level", ['access_level' => 'neighbour'])->assertSessionHasNoErrors();
    $teen->refresh()->password_set_at = now();
    $teen->save();
    $this->actingAs($secretary)->post("/contacts/{$teen->id}/password-link")->assertSessionHasNoErrors();
    // A carer cannot move a log-in's email, so the teen changes it themselves.
    $this->actingAs($teen->fresh())->patch('/me', ['email' => 'made-up-teen-new@example.test'])->assertSessionHasNoErrors();

    Mail::assertSent(Invitation::class, fn ($m) => $m->hasTo('made-up-teen@example.test') && ! $m->hasTo($carer->email));
    Mail::assertSent(PasswordLink::class, fn ($m) => $m->hasTo('made-up-teen@example.test') && ! $m->hasTo($carer->email));
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('made-up-teen@example.test') && ! $m->hasTo($carer->email));
    Mail::assertNotSent(Invitation::class, fn ($m) => $m->hasTo($carer->email));
    Mail::assertNotSent(PasswordLink::class, fn ($m) => $m->hasTo($carer->email));
    Mail::assertNotSent(LoginEmailChanged::class, fn ($m) => $m->hasTo($carer->email));
});
