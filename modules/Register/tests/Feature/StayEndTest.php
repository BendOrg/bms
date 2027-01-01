<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Contacts\Connection;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\WhoLivesWhere;

// A stay that runs longer than planned gets a later expected end, from an officer or the lot's owner,
// audited and with nothing withdrawn, so the person keeps their access (#325).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->lot = Lot::factory()->create(['lot_no' => '7']);
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
    $this->sitter = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    $this->stay = Occupancy::factory()->create(['contact_id' => $this->sitter->id, 'household_id' => $this->household->id,
        'role' => 'house_sitter', 'moved_in' => '2027-01-01', 'expected_until' => '2027-01-31']);
});

function seOfficer(): Contact
{
    return Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]);
}

it("lets an officer move a stay's expected end, audited, so it keeps counting", function () {
    $this->actingAs(seOfficer())->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()->assertSee('Change the expected end');

    $this->post("/register/occupancies/{$this->stay->id}/expected-until", ['expected_until' => '2027-03-15'])
        ->assertRedirect("/register/lots/{$this->lot->id}")->assertSessionHasNoErrors();

    $stay = $this->stay->fresh();
    expect($stay->expected_until->toDateString())->toBe('2027-03-15')
        ->and($stay->withdrawn_at)->toBeNull()
        ->and(Occupancy::count())->toBe(1)
        ->and(AuditEntry::query()->where('subject_type', $stay->getMorphClass())->where('subject_id', $stay->id)->where('action', 'update')->exists())->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00', 'Australia/Sydney'));
    expect(app(WhoLivesWhere::class)->visibleLotIds($this->sitter))->toBe([$this->lot->id])
        ->and(Connection::endedOn($this->sitter, CarbonImmutable::parse('2027-02-10'), app(PolicySettings::class)))->toBeNull();
});

it('lets an officer correct an expected end that has already passed, but not to before the move-in', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00', 'Australia/Sydney'));
    $this->actingAs(seOfficer());

    $this->post("/register/occupancies/{$this->stay->id}/expected-until", ['expected_until' => '2026-12-31'])
        ->assertSessionHasErrors(['expected_until' => 'The expected end cannot be before the moving-in date (2027-01-01).']);
    $this->post("/register/occupancies/{$this->stay->id}/expected-until", ['expected_until' => ''])->assertSessionHasErrors('expected_until');
    expect($this->stay->fresh()->expected_until->toDateString())->toBe('2027-01-31');

    $this->post("/register/occupancies/{$this->stay->id}/expected-until", ['expected_until' => '2027-02-28'])->assertSessionHasNoErrors();
    expect($this->stay->fresh()->expected_until->toDateString())->toBe('2027-02-28');
});

it('changes only the expected end of a stay that has not ended', function () {
    $home = Occupancy::factory()->create(['contact_id' => Contact::factory()->create()->id, 'household_id' => $this->household->id, 'role' => 'tenant', 'moved_in' => '2026-01-01']);
    $ended = Occupancy::factory()->create(['contact_id' => Contact::factory()->create()->id, 'household_id' => $this->household->id, 'role' => 'visitor', 'moved_in' => '2026-01-01', 'expected_until' => '2026-02-01', 'moved_out' => '2026-02-01']);
    $this->actingAs(seOfficer());

    $this->post("/register/occupancies/{$home->id}/expected-until", ['expected_until' => '2027-03-01'])->assertNotFound();
    $this->post("/register/occupancies/{$ended->id}/expected-until", ['expected_until' => '2027-03-01'])->assertNotFound();
    expect($home->fresh()->expected_until)->toBeNull()->and($ended->fresh()->expected_until->toDateString())->toBe('2026-02-01');
});

it("lets the lot's owner move the expected end from today on, logged for the Admin Team", function () {
    $owner = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    LotOwner::factory()->create(['lot_id' => $this->lot->id, 'contact_id' => $owner->id, 'owned_from' => '2020-01-01']);
    $this->actingAs($owner)->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()->assertSee('Change the expected end');
    $url = "/my-lots/{$this->lot->id}/stays/{$this->stay->id}/expected-until";

    $this->post($url, ['expected_until' => '2027-01-19'])
        ->assertSessionHasErrors(['expected_until' => 'The expected end cannot be before today (2027-01-20). Ask whoever keeps the register to correct an earlier date.']);

    $this->post($url, ['expected_until' => '2027-04-01'])->assertRedirect("/register/lots/{$this->lot->id}")->assertSessionHasNoErrors();
    expect($this->stay->fresh()->expected_until->toDateString())->toBe('2027-04-01');

    $change = OwnerChange::sole();
    expect($change->kind)->toBe('stay_end')->and($change->occupancy_id)->toBe($this->stay->id)->and($change->contact_id)->toBe($this->sitter->id);
});

it('refuses the expected end to anyone else', function () {
    $this->actingAs($this->sitter);
    $this->post("/register/occupancies/{$this->stay->id}/expected-until", ['expected_until' => '2027-04-01'])->assertForbidden();
    $this->post("/my-lots/{$this->lot->id}/stays/{$this->stay->id}/expected-until", ['expected_until' => '2027-04-01'])->assertForbidden();
    expect($this->stay->fresh()->expected_until->toDateString())->toBe('2027-01-31');
});

it('asks for the expected end in a pop-up, and opens it again when the date is refused', function () {
    $page = "/register/lots/{$this->lot->id}";
    $dialog = "expected-end-{$this->stay->id}";

    $this->actingAs(seOfficer())->get($page)->assertOk()
        ->assertSee("data-dialog-open=\"{$dialog}\"", false)
        ->assertSee("<dialog id=\"{$dialog}\"", false);

    $this->followingRedirects()->from($page)
        ->post("/register/occupancies/{$this->stay->id}/expected-until", ['expected_until' => '', 'dialog' => $dialog])
        ->assertOk()
        ->assertSee("<dialog id=\"{$dialog}\" data-open-on-load", false);
});
