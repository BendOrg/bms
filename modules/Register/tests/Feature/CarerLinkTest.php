<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;

beforeEach(function () {
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function clLink(Contact $person, Contact $carer, array $attributes = []): CarerLink
{
    return CarerLink::factory()->create(['contact_id' => $person->id, 'carer_contact_id' => $carer->id] + $attributes);
}

it('keeps a link running up to the day before its end date', function () {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->withoutLogin()->create();
    clLink($child, $carer, ['from' => '2027-01-20', 'to' => '2027-01-21']);

    expect($carer->isCarerOf($child))->toBeTrue()
        ->and($carer->isCarerOf($child, CarbonImmutable::parse('2027-01-21')))->toBeFalse()
        ->and($carer->isCarerOf($child, CarbonImmutable::parse('2027-01-19')))->toBeFalse();
});

function clStaff(string $level = 'admin-team'): Contact
{
    $staff = Contact::factory()->inGroup($level)->create();
    test()->actingAs($staff);

    return $staff;
}

it('lets the Secretary add a carer from the contact page, audited', function () {
    clStaff();
    $child = Contact::factory()->withoutLogin()->create(['first_name' => 'Little', 'last_name' => 'One']);
    $carer = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Parent']);

    $this->get("/contacts/{$child->id}")->assertOk()->assertSee('Add a carer or parent');
    $this->post("/contacts/{$child->id}/carers", ['carer_contact_id' => $carer->id, 'from' => '2027-01-01'])
        ->assertRedirect("/contacts/{$child->id}")->assertSessionHasNoErrors();

    $link = CarerLink::sole();
    expect($link->contact_id)->toBe($child->id)->and($link->carer_contact_id)->toBe($carer->id)
        ->and($link->from->toDateString())->toBe('2027-01-01')->and($link->to)->toBeNull()
        ->and(AuditEntry::query()->where('subject_type', $link->getMorphClass())->where('subject_id', $link->id)->where('action', 'create')->where('module', 'register')->exists())->toBeTrue();

    $this->get("/contacts/{$child->id}")->assertSee('Made-up Parent');
});

it('refuses a contact as their own carer', function () {
    clStaff();
    $person = Contact::factory()->create();

    $this->post("/contacts/{$person->id}/carers", ['carer_contact_id' => $person->id, 'from' => '2027-01-01'])
        ->assertSessionHasErrors(['carer_contact_id' => 'A contact cannot be their own carer.']);
    expect(CarerLink::count())->toBe(0);
    expect(fn () => clLink($person, $person))->toThrow(InvalidArgumentException::class);
});

it('refuses a second current link for the same pair, but not after the first has ended', function () {
    clStaff();
    $child = Contact::factory()->withoutLogin()->create();
    $carer = Contact::factory()->create();
    $first = clLink($child, $carer, ['from' => '2026-01-01']);

    $this->post("/contacts/{$child->id}/carers", ['carer_contact_id' => $carer->id, 'from' => '2027-01-15'])
        ->assertSessionHasErrors(['carer_contact_id' => "{$carer->name} already looks after {$child->name}."]);
    expect(CarerLink::count())->toBe(1);

    $first->forceFill(['to' => '2027-01-10'])->save();
    $this->post("/contacts/{$child->id}/carers", ['carer_contact_id' => $carer->id, 'from' => '2027-01-15'])->assertSessionHasNoErrors();
    expect(CarerLink::count())->toBe(2);
});

it('refuses an organisation as a carer or as the one looked after', function () {
    clStaff();
    $org = Contact::factory()->organisation()->create();
    $person = Contact::factory()->create();

    $this->post("/contacts/{$person->id}/carers", ['carer_contact_id' => $org->id, 'from' => '2027-01-01'])
        ->assertSessionHasErrors(['carer_contact_id' => 'An organisation cannot be a carer or be looked after.']);
    $this->post("/contacts/{$org->id}/carers", ['carer_contact_id' => $person->id, 'from' => '2027-01-01'])
        ->assertSessionHasErrors(['carer_contact_id' => 'An organisation cannot be a carer or be looked after.']);
    expect(CarerLink::count())->toBe(0);
    expect(fn () => clLink($person, $org))->toThrow(InvalidArgumentException::class)
        ->and(fn () => clLink($org, $person))->toThrow(InvalidArgumentException::class);
});

it('ends a link on a date, audited', function () {
    clStaff('finance-team');
    $child = Contact::factory()->withoutLogin()->create();
    $carer = Contact::factory()->create();
    $link = clLink($child, $carer, ['from' => '2026-01-01']);

    $this->post("/register/carer-links/{$link->id}/end", ['to' => '2025-12-01'])->assertSessionHasErrors('to');
    $this->post("/register/carer-links/{$link->id}/end", ['to' => '2027-01-20'])
        ->assertRedirect("/contacts/{$child->id}")->assertSessionHasNoErrors();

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
        ->assertRedirect("/contacts/{$child->id}")->assertSessionHasNoErrors();

    expect($link->fresh()->withdrawal_reason)->toBe('Entered by mistake')
        ->and($carer->isCarerOf($child))->toBeFalse()
        ->and(AuditEntry::query()->where('subject_id', $link->id)->where('subject_type', $link->getMorphClass())->where('action', 'withdraw')->exists())->toBeTrue();
    expect(fn () => $link->fresh()->delete())->toThrow(LogicException::class);
});

it('keeps the carer controls to the Secretary and Treasurer', function (string $level) {
    $child = Contact::factory()->withoutLogin()->create();
    $carer = Contact::factory()->create();
    $link = clLink($child, $carer);
    $user = Contact::factory()->inGroup($level)->create();

    $this->actingAs($user)->post("/contacts/{$child->id}/carers", ['carer_contact_id' => $user->id, 'from' => '2027-01-01'])->assertForbidden();
    $this->actingAs($user)->post("/register/carer-links/{$link->id}/end", ['to' => '2027-01-20'])->assertForbidden();
    $this->actingAs($user)->post("/register/carer-links/{$link->id}/withdraw", ['reason' => 'No'])->assertForbidden();
    $this->actingAs($carer)->post("/register/carer-links/{$link->id}/end", ['to' => '2027-01-20'])->assertForbidden();

    expect(CarerLink::count())->toBe(1)->and($link->fresh()->to)->toBeNull()->and($link->fresh()->withdrawn_at)->toBeNull();
})->with(['residents', 'bookkeepers', 'auditors', 'convenors']);

it('asks the end date and the reason for a link in pop-ups behind buttons, and reopens one that was refused', function () {
    clStaff();
    $child = Contact::factory()->withoutLogin()->create();
    $link = clLink($child, Contact::factory()->create(), ['from' => '2026-01-01']);

    $html = $this->get("/contacts/{$child->id}")->assertOk()->getContent();
    foreach (["end-carer-{$link->id}" => 'name="to"', "withdraw-carer-{$link->id}" => 'name="reason"'] as $id => $field) {
        expect($html)->toContain("data-dialog-open=\"{$id}\"")
            ->and(Str::between($html, "<dialog id=\"{$id}\"", '</dialog>'))->toContain($field);
    }
    expect(Str::before($html, "<dialog id=\"end-carer-{$link->id}\""))->not->toContain('name="to"');

    $this->followingRedirects()->from("/contacts/{$child->id}")
        ->post("/register/carer-links/{$link->id}/withdraw", ['reason' => ' ', 'dialog' => "withdraw-carer-{$link->id}"])
        ->assertOk()->assertSee("<dialog id=\"withdraw-carer-{$link->id}\" data-open-on-load", false);
});
