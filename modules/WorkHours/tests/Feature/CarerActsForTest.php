<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Mail\ConfirmLoginEmail;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Mail\TaskDeclined;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.hours_per_period' => '24']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** An adult tenant on a lot of their own. */
function caTenant(array $attributes = [], bool $login = true): Contact
{
    $contact = ($login ? Contact::factory()->inGroup('residents') : Contact::factory()->withoutLogin())->create($attributes + ['details_confirmed_at' => now()]);
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    Occupancy::factory()->create(['contact_id' => $contact->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    return $contact;
}

/** A tenant with no email and no log-in, looked after by a carer who lives off Bend. */
function caLookedAfter(): array
{
    $carer = Contact::factory()->inGroup('residents')->create(['first_name' => 'Carla', 'last_name' => 'Carer']);
    $tenant = caTenant(['first_name' => 'Terry', 'last_name' => 'Tenant', 'email' => null], false);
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
        ->assertSee('Terry Tenant’s entries')
        ->assertDontSee('My entries')
        ->assertSee('5 of 24')
        ->assertSee('19 hours to go')
        ->assertSee('Made-up weeding for Terry')
        ->assertDontSee('Made-up own hours');
});

it('offers a switch between one\'s own hours and each person one looks after', function () {
    [$carer, $tenant] = caLookedAfter();

    $this->actingAs($carer)->get('/work-hours')
        ->assertOk()
        ->assertSee('aria-label="Whose hours"', false)
        ->assertSeeInOrder(['value="" selected', 'Me', "value=\"{$tenant->id}\"", 'Terry Tenant'], false)
        ->assertDontSee("value=\"{$tenant->id}\" selected", false);

    // The person stays chosen in the same form as the period, so moving between periods keeps to them.
    $this->actingAs($carer)->get("/work-hours?person={$tenant->id}")
        ->assertOk()
        ->assertSee("value=\"{$tenant->id}\" selected", false);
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
    $this->actingAs($carer)->get('/work-hours')->assertOk()->assertDontSee('aria-label="Whose hours"', false);
})->with(['ended', 'withdrawn']);

it('lets a leaving user see only their own hours', function () {
    [$carer, $tenant] = caLookedAfter();
    $carer->login = LoginKind::LeavingUser;
    $carer->save();

    $this->actingAs($carer)->get("/work-hours?person={$tenant->id}")->assertForbidden();
    $this->actingAs($carer)->get("/work-hours?person={$carer->id}")->assertOk();
    $this->actingAs($carer)->get('/work-hours')->assertOk()->assertDontSee('aria-label="Whose hours"', false);
});

it('offers the person one looks after on the record form', function () {
    [$carer] = caLookedAfter();

    $this->actingAs($carer)->get('/work-hours/record')->assertOk()->assertSee('Terry Tenant');
});

it('mails a declined task to both carers of a child with no email, and says whose hours they were', function () {
    Mail::fake();
    $project = Project::factory()->create();
    $officer = Contact::factory()->inGroup('finance-team')->create();
    $mum = Contact::factory()->inGroup('residents')->create();
    $dad = Contact::factory()->withoutLogin()->create();
    $child = Contact::factory()->child($mum)->create(['first_name' => 'Kiki', 'last_name' => 'Kid']);
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $dad->id, 'from' => '2020-01-01']);
    $task = Task::factory()->create(['project_id' => $project->id, 'added_by' => $mum->id]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $child->id, 'credit_contact_id' => $child->id, 'work_date' => '2027-01-12']);

    $this->actingAs($officer)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();

    Mail::assertSent(TaskDeclined::class, 2);
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($mum->email));
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $m) => $m->hasTo($dad->email));

    $html = (new TaskDeclined($task->fresh(), own: false, lookedAfter: [$child], pages: [$child]))->render();
    expect($html)->toContain('Kiki Kid')->toContain('/work-hours?person='.$child->id);
});

it('sends log-in mails to the contact\'s own address, never to their carers', function () {
    Mail::fake();
    $carer = Contact::factory()->inGroup('residents')->create(['email' => 'made-up-carer@example.test']);
    $teen = Contact::factory()->withoutLogin()->caredForBy($carer)->create(['email' => 'made-up-teen@example.test']);
    $secretary = Contact::factory()->systemAdmin()->create();

    $this->actingAs($secretary)->post("/contacts/{$teen->id}/login", ['login' => 'user'])->assertSessionHasNoErrors();
    $teen->refresh()->password_set_at = now();
    $teen->save();
    StarterGroups::ensure('residents')->addMember($teen, $secretary);
    // A carer cannot move a log-in's email, so the teen changes it themselves.
    $teen->refresh()->password = 'password';
    $teen->save();
    $this->actingAs($teen->fresh())->post('/me/email', ['email' => 'made-up-teen-new@example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
    Mail::assertSent(ConfirmLoginEmail::class, function ($m) {
        $this->post(parse_url($m->url, PHP_URL_PATH))->assertRedirect('/me');

        return $m->hasTo('made-up-teen-new@example.test');
    });

    Mail::assertSent(Invitation::class, fn ($m) => $m->hasTo('made-up-teen@example.test') && ! $m->hasTo($carer->email));
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('made-up-teen@example.test') && ! $m->hasTo($carer->email));
    Mail::assertNotSent(Invitation::class, fn ($m) => $m->hasTo($carer->email));
    Mail::assertNotSent(LoginEmailChanged::class, fn ($m) => $m->hasTo($carer->email));
});

it('lets a current carer print the pre-filled paper sheet of the person they look after', function () {
    [$carer, $tenant, $link] = caLookedAfter();

    $this->actingAs($carer)->get('/work-hours/paper/print?person='.$tenant->id)->assertOk()->assertSee('Terry Tenant');

    // Their name is on the list from the start, and on a stranger's it is not; the tile on their hours leads there (#482).
    $option = '<option value="'.$tenant->id.'"';
    $this->get('/work-hours/paper/print?person='.$carer->id)->assertOk()->assertSee($option, false)->assertSee('<option value="'.$carer->id.'"', false);
    $this->get('/work-hours?person='.$tenant->id)->assertOk()->assertSee('href="/work-hours/paper/print?person='.$tenant->id.'"', false);
    $this->actingAs(Contact::factory()->inGroup('residents')->create())->get('/work-hours/paper/print')->assertOk()->assertDontSee($option, false);

    // A leaving user prints only their own, even for someone they still look after.
    $carer->login = LoginKind::LeavingUser;
    $carer->save();
    $this->actingAs($carer->fresh())->get('/work-hours/paper/print?person='.$tenant->id)->assertForbidden();

    // Once the link has ended, the sheet is no longer theirs to print.
    $other = Contact::factory()->inGroup('residents')->create();
    CarerLink::factory()->create(['contact_id' => $tenant->id, 'carer_contact_id' => $other->id, 'from' => '2020-01-01', 'to' => '2027-01-01']);
    $this->actingAs($other)->get('/work-hours/paper/print?person='.$tenant->id)->assertForbidden();
});

it('sends a carer who worked hours for the child they look after one declined-task mail, about the child\'s record', function () {
    Mail::fake();
    $project = Project::factory()->create();
    $officer = Contact::factory()->inGroup('finance-team')->create();
    $mum = Contact::factory()->inGroup('residents')->create();
    $child = Contact::factory()->child($mum)->create(['first_name' => 'Kiki', 'last_name' => 'Kid']);
    $task = Task::factory()->create(['project_id' => $project->id, 'added_by' => $mum->id]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $mum->id, 'credit_contact_id' => $child->id, 'work_date' => '2027-01-12']);

    $this->actingAs($officer)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();

    Mail::assertSent(TaskDeclined::class, 1);
    Mail::assertSent(TaskDeclined::class, function (TaskDeclined $mail) use ($mum, $child) {
        $html = $mail->render();

        return $mail->hasTo($mum->email)
            && str_contains($html, 'Hours you worked on it that counted for Kiki Kid no longer count')
            && str_contains($html, '/work-hours?person='.$child->id)
            && ! str_contains($html, 'your record');
    });
});

it('tells a worker whose hours counted for someone else that they stay on that person\'s record', function () {
    Mail::fake();
    $project = Project::factory()->create();
    $officer = Contact::factory()->inGroup('finance-team')->create();
    $worker = caTenant(['first_name' => 'Wanda', 'last_name' => 'Worker']);
    $housemate = caTenant(['first_name' => 'Hal', 'last_name' => 'Housemate']);
    $task = Task::factory()->create(['project_id' => $project->id, 'added_by' => $worker->id]);
    Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $worker->id, 'credit_contact_id' => $housemate->id, 'work_date' => '2027-01-12']);

    $this->actingAs($officer)->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up: not group work'])->assertSessionHasNoErrors();

    Mail::assertSent(TaskDeclined::class, 2);
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $mail) => $mail->hasTo($worker->email)
        && str_contains($mail->render(), "They stay on Hal Housemate's record")
        && ! str_contains($mail->render(), 'your record'));
    Mail::assertSent(TaskDeclined::class, fn (TaskDeclined $mail) => $mail->hasTo($housemate->email)
        && str_contains($mail->render(), 'They stay on your record'));
});
