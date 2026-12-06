<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    RulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function clTask(): Task
{
    return Task::factory()->approved()->create();
}

/** Records hours as $carer, counting for $person. */
function clRecordFor(Contact $carer, Contact $person, Task $task, string $date = '2027-01-15')
{
    return test()->actingAs($carer)->post('/work-hours/record', [
        'task_id' => $task->id, 'work_date' => $date, 'hours' => '2', 'note' => 'Made-up weeding',
        'credit_contact_id' => $person->id,
    ]);
}

function clLink(Contact $person, Contact $carer, array $attributes = []): CarerLink
{
    return CarerLink::factory()->create(['contact_id' => $person->id, 'carer_contact_id' => $carer->id] + $attributes);
}

it('lets each of two carers see and record for a child', function () {
    $mum = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Mum']);
    $dad = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Dad']);
    $child = Contact::factory()->child($mum)->create(['first_name' => 'Little', 'last_name' => 'One', 'phone' => '0400 999 999']);
    clLink($child, $dad);
    $task = clTask();

    expect($child->carers()->pluck('id')->sort()->values()->all())->toBe([$mum->id, $dad->id])
        ->and($mum->caredFor()->pluck('id')->all())->toBe([$child->id])
        ->and($dad->isCarerOf($child))->toBeTrue()
        ->and($child->isCarerOf($dad))->toBeFalse();

    foreach ([$mum, $dad] as $i => $carer) {
        expect(Gate::forUser($carer)->allows('see-person', $child))->toBeTrue();
        $this->actingAs($carer)->get("/register/people/{$child->id}")->assertOk()->assertSee('0400 999 999');
        $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()->assertSee('Little');
        $this->actingAs($carer)->get('/me')->assertOk()->assertSee('Little One');
        clRecordFor($carer, $child, $task, '2027-01-1'.(5 + $i))->assertSessionHasNoErrors();
    }

    expect(Entry::query()->where('credit_contact_id', $child->id)->count())->toBe(2);
});

it('lets a carer who lives off Bend act for the person', function () {
    $carer = Contact::factory()->create(['first_name' => 'Off', 'last_name' => 'Bend']);
    $tenant = Contact::factory()->withoutLogin()->create(['first_name' => 'Quiet', 'last_name' => 'Tenant', 'email' => null, 'birth_date' => '1950-01-01']);
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    clLink($tenant, $carer, ['from' => '2026-06-01']);
    $task = clTask();

    expect(Occupancy::query()->where('contact_id', $carer->id)->exists())->toBeFalse();

    $this->actingAs($carer)->get("/register/people/{$tenant->id}")->assertOk();
    $this->actingAs($carer)->get("/me?person={$tenant->id}")->assertOk()->assertSee('Quiet');
    $this->actingAs($carer)->patch("/me?person={$tenant->id}", ['first_name' => 'Quiet', 'last_name' => 'Tenant', 'phone' => '0400 123 456', 'groups_sent' => 1])
        ->assertSessionHasNoErrors();
    expect($tenant->fresh()->phone)->toBe('0400 123 456');

    clRecordFor($carer, $tenant, $task)->assertSessionHasNoErrors();
    expect(Entry::query()->sole()->credit_contact_id)->toBe($tenant->id);
});

it('refuses a carer whose link has ended or was withdrawn', function (string $how) {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->withoutLogin()->create(['first_name' => 'Little', 'last_name' => 'One', 'phone' => '0400 999 999']);
    $link = clLink($child, $carer, ['from' => '2020-01-01']);
    match ($how) {
        // The end date is the first day the link no longer runs, as a moving-out date.
        'ended today' => $link->update(['to' => '2027-01-20']),
        'ended earlier' => $link->update(['to' => '2026-12-01']),
        'withdrawn' => $link->withdraw('Entered by mistake'),
        'not yet begun' => $link->update(['from' => '2027-02-01']),
    };
    $task = clTask();

    expect($child->carers())->toBeEmpty()
        ->and($carer->caredFor())->toBeEmpty()
        ->and($carer->isCarerOf($child))->toBeFalse()
        ->and(Gate::forUser($carer)->allows('see-person', $child))->toBeFalse();

    $this->actingAs($carer)->get("/register/people/{$child->id}")->assertForbidden();
    $this->actingAs($carer)->get("/me?person={$child->id}")->assertForbidden();
    $this->actingAs($carer)->patch("/me?person={$child->id}", ['first_name' => 'X', 'last_name' => 'Y', 'phone' => '1'])->assertForbidden();
    $this->actingAs($carer)->get('/me')->assertOk()->assertDontSee('Little One');
    clRecordFor($carer, $child, $task)->assertSessionHasErrors('credit_contact_id');

    expect($child->fresh()->phone)->toBe('0400 999 999')->and(Entry::query()->count())->toBe(0);
})->with(['ended today', 'ended earlier', 'withdrawn', 'not yet begun']);

it('keeps a link running up to the day before its end date', function () {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->withoutLogin()->create();
    clLink($child, $carer, ['from' => '2027-01-20', 'to' => '2027-01-21']);

    expect($carer->isCarerOf($child))->toBeTrue()
        ->and($carer->isCarerOf($child, CarbonImmutable::parse('2027-01-21')))->toBeFalse()
        ->and($carer->isCarerOf($child, CarbonImmutable::parse('2027-01-19')))->toBeFalse();
});

it('lists a child in the household they live in', function () {
    $carerLot = Lot::factory()->create(['lot_no' => '1']);
    $childLot = Lot::factory()->create(['lot_no' => '2']);
    $carer = Contact::factory()->create(['first_name' => 'Carer', 'last_name' => 'Madeup', 'birth_date' => '1980-01-01']);
    $child = Contact::factory()->child($carer)->create(['first_name' => 'Kiddo', 'last_name' => 'Madeup', 'birth_date' => '2018-01-01']);
    Occupancy::factory()->create(['contact_id' => $carer->id, 'household_id' => Household::factory()->create(['lot_id' => $carerLot->id])->id, 'role' => 'tenant']);
    Occupancy::factory()->create(['contact_id' => $child->id, 'household_id' => Household::factory()->create(['lot_id' => $childLot->id])->id, 'role' => 'family']);

    $this->actingAs(Contact::factory()->level(AccessLevel::Bookkeeper)->create())
        ->get('/work-hours/periods/2027-01-01')->assertOk()
        ->assertSeeInOrder(['Lot 1', 'Carer Madeup', 'Lot 2', 'Kiddo Madeup'])
        ->assertDontSee('listed under their carer');
});

function clStaff(AccessLevel $level = AccessLevel::Secretary): Contact
{
    $staff = Contact::factory()->level($level)->create();
    test()->actingAs($staff);

    return $staff;
}

it('lets the Secretary add a carer from the person page, audited', function () {
    clStaff();
    $child = Contact::factory()->withoutLogin()->create(['first_name' => 'Little', 'last_name' => 'One']);
    $carer = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Parent']);

    $this->get("/register/people/{$child->id}")->assertOk()->assertSee('Add a carer or parent');
    $this->post("/register/people/{$child->id}/carers", ['carer_contact_id' => $carer->id, 'from' => '2027-01-01'])
        ->assertRedirect("/register/people/{$child->id}")->assertSessionHasNoErrors();

    $link = CarerLink::sole();
    expect($link->contact_id)->toBe($child->id)->and($link->carer_contact_id)->toBe($carer->id)
        ->and($link->from->toDateString())->toBe('2027-01-01')->and($link->to)->toBeNull()
        ->and(AuditEntry::query()->where('subject_type', $link->getMorphClass())->where('subject_id', $link->id)->where('action', 'create')->where('module', 'register')->exists())->toBeTrue();

    $this->get("/register/people/{$child->id}")->assertSee('Made-up Parent');
});

it('refuses a contact as their own carer', function () {
    clStaff();
    $person = Contact::factory()->create();

    $this->post("/register/people/{$person->id}/carers", ['carer_contact_id' => $person->id, 'from' => '2027-01-01'])
        ->assertSessionHasErrors(['carer_contact_id' => 'A contact cannot be their own carer.']);
    expect(CarerLink::count())->toBe(0);
    expect(fn () => clLink($person, $person))->toThrow(InvalidArgumentException::class);
});

it('refuses a second current link for the same pair, but not after the first has ended', function () {
    clStaff();
    $child = Contact::factory()->withoutLogin()->create();
    $carer = Contact::factory()->create();
    $first = clLink($child, $carer, ['from' => '2026-01-01']);

    $this->post("/register/people/{$child->id}/carers", ['carer_contact_id' => $carer->id, 'from' => '2027-01-15'])
        ->assertSessionHasErrors(['carer_contact_id' => "{$carer->name} already looks after {$child->name}."]);
    expect(CarerLink::count())->toBe(1);

    $first->update(['to' => '2027-01-10']);
    $this->post("/register/people/{$child->id}/carers", ['carer_contact_id' => $carer->id, 'from' => '2027-01-15'])->assertSessionHasNoErrors();
    expect(CarerLink::count())->toBe(2);
});

it('refuses an organisation as a carer or as the one looked after', function () {
    clStaff();
    $org = Contact::factory()->organisation()->create();
    $person = Contact::factory()->create();

    $this->post("/register/people/{$person->id}/carers", ['carer_contact_id' => $org->id, 'from' => '2027-01-01'])
        ->assertSessionHasErrors(['carer_contact_id' => 'An organisation cannot be a carer or be looked after.']);
    $this->post("/register/people/{$org->id}/carers", ['carer_contact_id' => $person->id, 'from' => '2027-01-01'])
        ->assertSessionHasErrors(['carer_contact_id' => 'An organisation cannot be a carer or be looked after.']);
    expect(CarerLink::count())->toBe(0);
    expect(fn () => clLink($person, $org))->toThrow(InvalidArgumentException::class)
        ->and(fn () => clLink($org, $person))->toThrow(InvalidArgumentException::class);
});

it('ends a link on a date, audited', function () {
    clStaff(AccessLevel::Treasurer);
    $child = Contact::factory()->withoutLogin()->create();
    $carer = Contact::factory()->create();
    $link = clLink($child, $carer, ['from' => '2026-01-01']);

    $this->post("/register/carer-links/{$link->id}/end", ['to' => '2025-12-01'])->assertSessionHasErrors('to');
    $this->post("/register/carer-links/{$link->id}/end", ['to' => '2027-01-20'])
        ->assertRedirect("/register/people/{$child->id}")->assertSessionHasNoErrors();

    expect($link->fresh()->to->toDateString())->toBe('2027-01-20')
        ->and($carer->isCarerOf($child))->toBeFalse()
        ->and(AuditEntry::query()->where('subject_id', $link->id)->where('subject_type', $link->getMorphClass())->where('action', 'update')->exists())->toBeTrue();
});

it('withdraws a link with a reason, audited', function () {
    clStaff();
    $child = Contact::factory()->withoutLogin()->create();
    $carer = Contact::factory()->create();
    $link = clLink($child, $carer);

    $this->post("/register/carer-links/{$link->id}/withdraw", ['reason' => ' '])->assertSessionHasErrors('reason');
    expect($link->fresh()->withdrawn_at)->toBeNull();

    $this->post("/register/carer-links/{$link->id}/withdraw", ['reason' => 'Entered by mistake'])
        ->assertRedirect("/register/people/{$child->id}")->assertSessionHasNoErrors();

    expect($link->fresh()->withdrawal_reason)->toBe('Entered by mistake')
        ->and($carer->isCarerOf($child))->toBeFalse()
        ->and(AuditEntry::query()->where('subject_id', $link->id)->where('subject_type', $link->getMorphClass())->where('action', 'withdraw')->exists())->toBeTrue();
    expect(fn () => $link->fresh()->delete())->toThrow(LogicException::class);
});

it('keeps the carer controls to the Secretary and Treasurer', function (AccessLevel $level) {
    $child = Contact::factory()->withoutLogin()->create();
    $carer = Contact::factory()->create();
    $link = clLink($child, $carer);
    $user = Contact::factory()->level($level)->create();

    $this->actingAs($user)->post("/register/people/{$child->id}/carers", ['carer_contact_id' => $user->id, 'from' => '2027-01-01'])->assertForbidden();
    $this->actingAs($user)->post("/register/carer-links/{$link->id}/end", ['to' => '2027-01-20'])->assertForbidden();
    $this->actingAs($user)->post("/register/carer-links/{$link->id}/withdraw", ['reason' => 'No'])->assertForbidden();
    $this->actingAs($carer)->post("/register/carer-links/{$link->id}/end", ['to' => '2027-01-20'])->assertForbidden();

    expect(CarerLink::count())->toBe(1)->and($link->fresh()->to)->toBeNull()->and($link->fresh()->withdrawn_at)->toBeNull();
})->with([AccessLevel::Neighbour, AccessLevel::Bookkeeper, AccessLevel::Auditor, AccessLevel::Convenor]);
