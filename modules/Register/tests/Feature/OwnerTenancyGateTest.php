<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Register\OwnerTenancies;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->lot = Lot::factory()->create();
});

function owns(Contact $person, Lot $lot, array $over = []): LotOwner
{
    return LotOwner::factory()->create($over + ['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2020-01-01']);
}

it('lets a current owner in the Residents group manage their lot', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    owns($owner, $this->lot);

    expect(app(OwnerTenancies::class)->mayManage($owner, $this->lot))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('manage-tenancies-on', $this->lot))->toBeTrue();
});

it('refuses a person who owns another lot', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    owns($owner, Lot::factory()->create());

    expect(app(OwnerTenancies::class)->mayManage($owner, $this->lot))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('manage-tenancies-on', $this->lot))->toBeFalse();
});

it('refuses an ownership ending today', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    owns($owner, $this->lot, ['owned_to' => '2027-01-20']);

    expect(app(OwnerTenancies::class)->mayManage($owner, $this->lot))->toBeFalse();
});

it('refuses a withdrawn ownership', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    owns($owner, $this->lot)->withdraw('Entered by mistake');

    expect(app(OwnerTenancies::class)->mayManage($owner, $this->lot))->toBeFalse();
});

it('refuses a leaving user', function () {
    $owner = Contact::factory()->leavingUser()->create();
    owns($owner, $this->lot);

    expect(app(OwnerTenancies::class)->mayManage($owner, $this->lot))->toBeFalse();
});

it('refuses an owner without the ability', function () {
    // The default contact joins Residents, so pick a group that lacks it.
    $owner = Contact::factory()->inGroup('house-sitters')->create();
    owns($owner, $this->lot);

    expect(app(OwnerTenancies::class)->mayManage($owner, $this->lot))->toBeFalse();
});

it('allows a system admin only on a lot they own', function () {
    $admin = Contact::factory()->systemAdmin()->create();

    expect(app(OwnerTenancies::class)->mayManage($admin, $this->lot))->toBeFalse();
    owns($admin, $this->lot);
    expect(app(OwnerTenancies::class)->mayManage($admin, $this->lot))->toBeTrue();
});

it('says whether a stay overlaps the ownership', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    owns($owner, $this->lot, ['owned_from' => '2023-01-01']);
    $household = Household::factory()->create(['lot_id' => $this->lot->id]);
    $stay = fn (array $over) => Occupancy::factory()->create($over + ['household_id' => $household->id, 'role' => 'tenant']);

    $before = $stay(['moved_in' => '2020-01-01', 'moved_out' => '2021-01-01']);
    $open = $stay(['moved_in' => '2022-01-01', 'moved_out' => null]);

    $tenancies = app(OwnerTenancies::class);
    $read = $tenancies->ownershipsOn($owner, $this->lot);
    expect($tenancies->overlapsOwnership($owner, $before))->toBeFalse()
        ->and($tenancies->overlapsOwnership($owner, $open))->toBeTrue()
        ->and($tenancies->overlapsAmong($before, $read))->toBeFalse()
        ->and($tenancies->overlapsAmong($open, $read))->toBeTrue();
});

it('records an owner change and marks it checked once, audited without names', function () {
    $owner = Contact::factory()->inGroup('residents')->create(['first_name' => 'Olive', 'last_name' => 'Ownerton']);
    $tenant = Contact::factory()->create(['first_name' => 'Tessa', 'last_name' => 'Tenantson']);
    $first = Contact::factory()->inGroup('admin-team')->create();
    $second = Contact::factory()->inGroup('admin-team')->create();

    $change = OwnerChange::record($this->lot, $owner, 'looked_up', null, $tenant);
    expect(OwnerChange::unchecked()->count())->toBe(1);

    $change->markChecked($first);
    $change->markChecked($second);

    $fresh = $change->fresh();
    expect($fresh->checked_by)->toBe($first->id)->and($fresh->checked_at)->not->toBeNull()
        ->and(OwnerChange::unchecked()->count())->toBe(0);

    $summaries = DB::table('audit_entries')->where('subject_type', $change->getMorphClass())->orderBy('id')->pluck('summary')->all();
    expect($summaries)->toBe([
        "Owner change #{$change->id}: looked_up on lot #{$this->lot->id}",
        "Owner change #{$change->id} checked",
    ]);
    foreach ($summaries as $summary) {
        expect($summary)->not->toContain('Olive')->not->toContain('Tessa')->not->toContain('Ownerton')->not->toContain('Tenantson');
    }
});

it('keeps the first check when two stale copies are checked', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    $first = Contact::factory()->inGroup('admin-team')->create();
    $second = Contact::factory()->inGroup('admin-team')->create();
    $change = OwnerChange::record($this->lot, $owner, 'moved_in');

    $a = OwnerChange::find($change->id);
    $b = OwnerChange::find($change->id);
    $a->markChecked($first);
    $b->markChecked($second);

    expect($change->fresh()->checked_by)->toBe($first->id)
        ->and($b->checked_by)->toBe($first->id)
        ->and(DB::table('audit_entries')->where('subject_type', $change->getMorphClass())->where('summary', "Owner change #{$change->id} checked")->count())->toBe(1);
});

it('counts an ownership that starts today', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    owns($owner, $this->lot, ['owned_from' => '2027-01-20']);

    expect(app(OwnerTenancies::class)->mayManage($owner, $this->lot))->toBeTrue();
});

it('does not overlap a stay that ends the day the ownership starts', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    owns($owner, $this->lot, ['owned_from' => '2023-01-01']);
    $household = Household::factory()->create(['lot_id' => $this->lot->id]);
    $stay = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2022-01-01', 'moved_out' => '2023-01-01']);

    $tenancies = app(OwnerTenancies::class);
    expect($tenancies->overlapsOwnership($owner, $stay))->toBeFalse()
        ->and($tenancies->overlapsAmong($stay, $tenancies->ownershipsOn($owner, $this->lot)))->toBeFalse();
});

it('does not overlap a stay that starts the day the ownership ends', function () {
    $owner = Contact::factory()->inGroup('residents')->create();
    owns($owner, $this->lot, ['owned_from' => '2020-01-01', 'owned_to' => '2022-01-01']);
    $household = Household::factory()->create(['lot_id' => $this->lot->id]);
    $after = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2022-01-01', 'moved_out' => null]);
    $during = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2021-01-01', 'moved_out' => null]);

    $tenancies = app(OwnerTenancies::class);
    $read = $tenancies->ownershipsOn($owner, $this->lot);
    expect($tenancies->overlapsOwnership($owner, $after))->toBeFalse()
        ->and($tenancies->overlapsAmong($after, $read))->toBeFalse()
        ->and($tenancies->overlapsOwnership($owner, $during))->toBeTrue()
        ->and($tenancies->overlapsAmong($during, $read))->toBeTrue();
});
