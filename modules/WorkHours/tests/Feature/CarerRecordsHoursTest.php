<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\RecordForm;
use Tests\Support\WorkHoursRulesFixture;

// A carer records work hours for the person they look after (#142: moved from Register's CarerLinkTest).

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function crhLink(Contact $person, Contact $carer, array $attributes = []): CarerLink
{
    return CarerLink::factory()->create(['contact_id' => $person->id, 'carer_contact_id' => $carer->id] + $attributes);
}

function crhTask(): Task
{
    return Task::factory()->approved()->create();
}

/** Records hours as $carer, counting for $person. */
function crhRecordFor(Contact $carer, Contact $person, Task $task, string $date = '2027-01-15')
{
    return test()->actingAs($carer)->post('/work-hours/record', RecordForm::line([
        'task_id' => $task->id, 'work_date' => $date, 'hours' => '2', 'note' => 'Made-up weeding',
        'credit_contact_id' => $person->id,
    ]));
}

it('lets each of two carers see and record for a child', function () {
    $mum = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Mum']);
    $dad = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Dad']);
    $child = Contact::factory()->child($mum)->create(['first_name' => 'Little', 'last_name' => 'One', 'phone' => '0400 999 999']);
    // Hours count only for someone who lived at Bend on the day (#417).
    Occupancy::factory()->create(['contact_id' => $child->id, 'role' => 'family']);
    crhLink($child, $dad);
    $task = crhTask();
    foreach ([$mum, $dad] as $carer) {
        GroupsFixture::member($task->project->group, $carer, '2020-01-01');
    }

    expect($child->carers()->pluck('id')->sort()->values()->all())->toBe([$mum->id, $dad->id])
        ->and($mum->caredFor()->pluck('id')->all())->toBe([$child->id])
        ->and($dad->isCarerOf($child))->toBeTrue()
        ->and($child->isCarerOf($dad))->toBeFalse();

    foreach ([$mum, $dad] as $i => $carer) {
        expect(Gate::forUser($carer)->allows('see-person', $child))->toBeTrue();
        $this->actingAs($carer)->get("/contacts/{$child->id}")->assertOk()->assertSee('0400 999 999');
        $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()->assertSee('Little');
        $this->actingAs($carer)->get('/me')->assertOk()->assertSee('Little One');
        crhRecordFor($carer, $child, $task, '2027-01-1'.(5 + $i))->assertSessionHasNoErrors();
    }

    expect(Entry::query()->where('credit_contact_id', $child->id)->count())->toBe(2);
});

it('lets a carer who lives off Bend act for the person', function () {
    $carer = Contact::factory()->create(['first_name' => 'Off', 'last_name' => 'Bend']);
    $tenant = Contact::factory()->withoutLogin()->create(['first_name' => 'Quiet', 'last_name' => 'Tenant', 'email' => null]);
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    crhLink($tenant, $carer, ['from' => '2026-06-01']);
    $task = crhTask();
    GroupsFixture::member($task->project->group, $carer, '2020-01-01');

    expect(Occupancy::query()->where('contact_id', $carer->id)->exists())->toBeFalse();

    $this->actingAs($carer)->get("/contacts/{$tenant->id}")->assertOk();
    $this->actingAs($carer)->get("/me?person={$tenant->id}")->assertOk()->assertSee('Quiet');
    $this->actingAs($carer)->patch("/me?person={$tenant->id}", ['first_name' => 'Quiet', 'last_name' => 'Tenant', 'phone' => '0400 123 456'])
        ->assertSessionHasNoErrors();
    expect($tenant->fresh()->phone)->toBe('0400 123 456');

    crhRecordFor($carer, $tenant, $task)->assertSessionHasNoErrors();
    expect(Entry::query()->sole()->credit_contact_id)->toBe($tenant->id);
});

it('refuses a carer whose link has ended or was withdrawn', function (string $how) {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->withoutLogin()->create(['first_name' => 'Little', 'last_name' => 'One', 'phone' => '0400 999 999']);
    $link = crhLink($child, $carer, ['from' => '2020-01-01']);
    match ($how) {
        // The end date is the first day the link no longer runs, as a moving-out date.
        'ended today' => $link->forceFill(['to' => '2027-01-20'])->save(),
        'ended earlier' => $link->forceFill(['to' => '2026-12-01'])->save(),
        'withdrawn' => $link->withdraw('Entered by mistake'),
        'not yet begun' => $link->forceFill(['from' => '2027-02-01'])->save(),
    };
    $task = crhTask();

    expect($child->carers())->toBeEmpty()
        ->and($carer->caredFor())->toBeEmpty()
        ->and($carer->isCarerOf($child))->toBeFalse()
        ->and(Gate::forUser($carer)->allows('see-person', $child))->toBeFalse();

    $this->actingAs($carer)->get("/contacts/{$child->id}")->assertForbidden();
    $this->actingAs($carer)->get("/me?person={$child->id}")->assertForbidden();
    $this->actingAs($carer)->patch("/me?person={$child->id}", ['first_name' => 'X', 'last_name' => 'Y', 'phone' => '1'])->assertForbidden();
    $this->actingAs($carer)->get('/me')->assertOk()->assertDontSee('Little One');
    crhRecordFor($carer, $child, $task)->assertSessionHasErrors('lines.0.credit_contact_id');

    expect($child->fresh()->phone)->toBe('0400 999 999')->and(Entry::query()->count())->toBe(0);
})->with(['ended today', 'ended earlier', 'withdrawn', 'not yet begun']);

it('lists a child in the household they live in', function () {
    $carerLot = Lot::factory()->create(['lot_no' => '1']);
    $childLot = Lot::factory()->create(['lot_no' => '2']);
    $carer = Contact::factory()->create(['first_name' => 'Carer', 'last_name' => 'Madeup']);
    $child = Contact::factory()->child($carer)->create(['first_name' => 'Kiddo', 'last_name' => 'Madeup']);
    Occupancy::factory()->create(['contact_id' => $carer->id, 'household_id' => Household::factory()->create(['lot_id' => $carerLot->id])->id, 'role' => 'tenant']);
    Occupancy::factory()->create(['contact_id' => $child->id, 'household_id' => Household::factory()->create(['lot_id' => $childLot->id])->id, 'role' => 'family']);

    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create())
        ->get('/work-hours/periods/2027-01-01')->assertOk()
        ->assertSeeInOrder(['Lot 1', 'Carer Madeup', 'Lot 2', 'Kiddo Madeup'])
        ->assertDontSee('listed under their carer');
});
