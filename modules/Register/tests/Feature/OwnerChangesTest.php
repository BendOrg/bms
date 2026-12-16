<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->lot = Lot::factory()->create();
    $this->owner = Contact::factory()->inGroup('residents')->create(['first_name' => 'Olive', 'last_name' => 'Owner']);
});

function ocChange(string $kind = 'moved_in', ?Contact $person = null): OwnerChange
{
    return OwnerChange::record(test()->lot, test()->owner, $kind, null, $person);
}

it('lists owner changes for the Admin Team, unchecked first', function () {
    $checker = Contact::factory()->inGroup('admin-team')->create(['first_name' => 'Cass', 'last_name' => 'Checker']);
    $tenant = Contact::factory()->create(['first_name' => 'Tess', 'last_name' => 'Tenant']);
    $old = ocChange('moved_out');
    $old->markChecked($checker);
    ocChange('moved_in', $tenant);

    $this->actingAs($checker)->get('/owner-changes')->assertOk()
        ->assertSeeInOrder(['Moved someone in', 'Tess Tenant', 'Checked', 'Moved someone out', 'Checked by Cass Checker on'])
        ->assertSee('Lot '.$this->lot->lot_no)
        ->assertSee('Olive Owner')
        ->assertSee('href="/register/lots/'.$this->lot->id.'"', false);
});

it('marks a change checked, audited, and keeps it listed', function () {
    $admin = Contact::factory()->inGroup('admin-team')->create();
    $change = ocChange();

    $this->actingAs($admin)->post("/owner-changes/{$change->id}/checked")->assertRedirect('/owner-changes');

    $change->refresh();
    expect($change->checked_by)->toBe($admin->id)->and($change->checked_at)->not->toBeNull();
    expect(AuditEntry::query()->where('summary', 'like', 'Owner change #'.$change->id.' checked')->exists())->toBeTrue();
    $this->actingAs($admin)->get('/owner-changes')->assertSee('Moved someone in')->assertSee('Checked by');
});

it('refuses residents and auditors', function () {
    $change = ocChange();
    foreach (['residents', 'auditors'] as $group) {
        $this->actingAs(Contact::factory()->inGroup($group)->create());
        $this->get('/owner-changes')->assertForbidden();
        $this->post("/owner-changes/{$change->id}/checked")->assertForbidden();
    }
    expect($change->fresh()->checked_at)->toBeNull();
});

it('shows the unchecked count on the Admin menu', function () {
    ocChange();
    ocChange('moved_out');
    $admin = Contact::factory()->inGroup('admin-team')->create();

    $this->actingAs($admin)->get('/me')->assertSee('Changes by owners and residents (2)')->assertSee('2 owner or resident changes', false);

    $this->actingAs(Contact::factory()->inGroup('residents')->create())->get('/me')->assertDontSee('Changes by owners and residents');
});

it('shows a removed tenant as Removed person N', function () {
    $tenant = Contact::factory()->create();
    ocChange('moved_in', $tenant);
    $tenant->forceFill(['first_name' => null, 'last_name' => null, 'email' => null, 'removed_at' => now()])->save();

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get('/owner-changes')
        ->assertSee('Removed person '.$tenant->id);
});

it('shows the heading, the column headers and each person\'s role', function () {
    $person = Contact::factory()->create(['first_name' => 'Fay', 'last_name' => 'Family']);
    $stay = Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'family']);
    OwnerChange::record($this->lot, $this->owner, 'moved_in', $stay, $person);

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get('/owner-changes')->assertOk()
        ->assertSee('Changes by owners and residents')
        ->assertSeeInOrder(['Who', 'What', 'Person', 'Role'])
        ->assertSeeInOrder(['Moved someone in', 'Fay Family', 'Family or partner']);
});

it('leaves the Role cell blank when the change has no stay', function () {
    // occupancy_id is a foreign key and a stay is never deleted, so "no stay" is the only way to have no role.
    $person = Contact::factory()->create(['first_name' => 'Nora', 'last_name' => 'Nostay']);
    OwnerChange::record($this->lot, $this->owner, 'looked_up', null, $person);

    $html = $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get('/owner-changes')->assertOk()->getContent();

    expect(preg_match('~<td>\s*Nora Nostay\s*</td>\s*<td>\s*</td>~', $html))->toBe(1);
});

it('refuses the person who made a change marking it checked (#195)', function () {
    $officerOwner = Contact::factory()->inGroup('admin-team')->create(['first_name' => 'Ola', 'last_name' => 'Officer']);
    $own = OwnerChange::record($this->lot, $officerOwner, 'moved_out');
    $other = ocChange();

    $this->actingAs($officerOwner)->get('/owner-changes')->assertOk()
        ->assertDontSee("/owner-changes/{$own->id}/checked", false)
        ->assertSee("/owner-changes/{$other->id}/checked", false)
        ->assertSee('Another officer checks this');
    $this->post("/owner-changes/{$own->id}/checked")->assertForbidden();
    expect($own->fresh()->checked_at)->toBeNull();
    expect(fn () => $own->markChecked($officerOwner))->toThrow(LogicException::class);
    expect($own->fresh()->checked_at)->toBeNull();

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->post("/owner-changes/{$own->id}/checked")->assertRedirect();
    expect($own->fresh()->checked_at)->not->toBeNull();
});

// An owner change is kept as it is: it is never withdrawn, nor deleted (#194).
it('never withdraws or deletes an owner change', function () {
    expect(in_array(NeverDeleted::class, class_uses_recursive(OwnerChange::class), true))->toBeFalse()
        ->and(fn () => (new OwnerChange)->delete())->toThrow(LogicException::class, 'OwnerChanges are kept, never deleted.');
});
