<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Occupancy\Moves;
use Modules\Register\Signatures\PolicySignatures;
use Modules\WorkHours\Models\CurrencyChoice;
use Tests\Support\PolicyFixture;

// "Check there is none, then add one" holds only when the parent row is locked before the check (#193):
// a lock on a set that may be empty does not stop a second insert. Each test shows the parent's lock comes
// before the check and the insert, and that a second identical request is refused.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
});

/**
 * Runs the request with the query log on and returns the SQL in order.
 *
 * @return list<string>
 */
function ilQueries(Closure $request): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $request();
    } finally {
        DB::disableQueryLog();
    }

    return collect(DB::getQueryLog())->pluck('query')->values()->all();
}

/**
 * The parent's row is locked, and only then is the child table read and written.
 *
 * @param  list<string>  $sql
 */
function ilLockedFirst(array $sql, string $parent, string $child): void
{
    $find = function (callable $match) use ($sql): ?int {
        foreach ($sql as $i => $q) {
            if ($match($q)) {
                return $i;
            }
        }

        return null;
    };
    $lock = $find(fn (string $q) => str_starts_with($q, 'select') && str_contains($q, "from `{$parent}`") && str_contains($q, 'for update'));
    $insert = $find(fn (string $q) => str_starts_with($q, "insert into `{$child}`"));

    expect($lock)->not->toBeNull("no lock on {$parent}")->and($insert)->not->toBeNull("no insert into {$child}");
    $checks = array_keys(array_filter($sql, fn (string $q, int $i) => $i > $lock && $i < $insert && str_starts_with($q, 'select') && str_contains($q, "from `{$child}`"), ARRAY_FILTER_USE_BOTH));
    expect($lock)->toBeLessThan($insert)
        ->and($checks)->not->toBe([], "{$child} is not checked between the lock on {$parent} and the insert");
}

it('locks the household before checking a signature, and refuses the second', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id, 'label' => '10a']);
    Occupancy::factory()->create(['contact_id' => Contact::factory()->create()->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $version = PolicySignatures::firstElectricityVersion('2020-01-01');
    $post = fn () => $this->post("/register/households/{$household->id}/signatures", ['policy_version_id' => $version->id, 'signed_on' => '2027-01-10']);

    ilLockedFirst(ilQueries(fn () => $post()->assertSessionHasNoErrors()), 'households', 'policy_signatures');
    $post()->assertSessionHasErrors('policy_version_id');
    expect(PolicySignature::count())->toBe(1);
});

it('locks the lot before checking a household label, adding or renaming, and refuses the second', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]));
    $lot = Lot::factory()->create();
    $post = fn () => $this->post("/register/lots/{$lot->id}/households", ['label' => '5b']);

    ilLockedFirst(ilQueries(fn () => $post()->assertSessionHasNoErrors()), 'lots', 'households');
    $post()->assertSessionHasErrors(['label' => 'This lot already has a household with that label.']);
    expect(Household::query()->where('lot_id', $lot->id)->where('label', '5b')->count())->toBe(1);

    $other = Household::factory()->create(['lot_id' => $lot->id, 'label' => '5c']);
    $sql = ilQueries(fn () => $this->patch("/register/households/{$other->id}/edit", ['label' => '5d'])->assertSessionHasNoErrors());
    $lock = collect($sql)->search(fn (string $q) => str_contains($q, 'from `lots`') && str_contains($q, 'for update'));
    $update = collect($sql)->search(fn (string $q) => str_starts_with($q, 'update `households`'));
    expect($lock)->not->toBeFalse()->and($update)->not->toBeFalse()->and($lock)->toBeLessThan($update);
    $this->patch("/register/households/{$other->id}/edit", ['label' => '5b'])->assertSessionHasErrors('label');
    expect($other->fresh()->label)->toBe('5d');
});

it('locks the household before checking a stay of your own, and refuses the second', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '', 'core.leaving_grace_days' => '7', 'register.stay_max_months' => '6'], '2026-01-01');
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id, 'label' => '7a']);
    $this->actingAs(Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]));
    $post = fn () => $this->post('/me/stays', ['household_id' => $household->id, 'role' => 'visitor', 'expected_until' => '2027-03-01']);

    ilLockedFirst(ilQueries(fn () => $post()->assertSessionHasNoErrors()), 'households', 'occupancies');
    $post()->assertSessionHasErrors(['household_id' => 'You already live or stay at that house.']);
    expect(Occupancy::query()->where('household_id', $household->id)->count())->toBe(1);
});

it('locks the person looked after before checking a carer link, and refuses the second', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $child = Contact::factory()->withoutLogin()->create();
    $carer = Contact::factory()->create();
    $post = fn () => $this->post("/contacts/{$child->id}/carers", ['carer_contact_id' => $carer->id, 'from' => '2027-01-01']);

    ilLockedFirst(ilQueries(fn () => $post()->assertSessionHasNoErrors()), 'contacts', 'carer_links');
    $post()->assertSessionHasErrors('carer_contact_id');
    expect(CarerLink::count())->toBe(1);
});

it('locks the ownership before checking a currency choice, and refuses the second', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());
    PolicyFixture::set('work-contributions', ['wh.alt_currency_name' => 'Sapphs'], '2016-01-01');
    $owner = LotOwner::factory()->create(['lot_id' => Lot::factory()->create()->id, 'owned_from' => '2020-01-01', 'contact_id' => Contact::factory()->create()->id]);
    $post = fn () => $this->post("/register/lot-owners/{$owner->id}/currency", ['currency' => 'alternative', 'effective_from' => '2027-01-01']);

    ilLockedFirst(ilQueries(fn () => $post()->assertSessionHasNoErrors()), 'lot_owners', 'currency_choices');
    $post()->assertSessionHasErrors('effective_from');
    expect(CurrencyChoice::count())->toBe(1);
});

it("locks the lot before checking its owners, so a lot's first owner is not added twice", function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]));
    $lot = Lot::factory()->create();
    $owner = Contact::factory()->create();
    $post = fn () => $this->post("/register/lots/{$lot->id}/owners", ['mode' => 'add', 'owner_kind' => 'existing', 'contact_id' => $owner->id, 'owned_from' => '2027-01-01']);

    ilLockedFirst(ilQueries(fn () => $post()->assertSessionHasNoErrors()), 'lots', 'lot_owners');
    $post()->assertSessionHasErrors(['owner_kind' => 'They are already an owner of this lot.']);
    expect(LotOwner::query()->where('lot_id', $lot->id)->count())->toBe(1);
});

it('locks the group before checking the convenor, and adds one convenor membership', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]));
    $group = Group::factory()->create();
    $person = Contact::factory()->create();
    $post = fn () => $this->post("/register/groups/{$group->id}/convenors", ['contact_id' => $person->id]);

    ilLockedFirst(ilQueries(fn () => $post()->assertSessionHasNoErrors()), 'groups', 'group_memberships');
    $post()->assertSessionHasNoErrors();
    expect(GroupMembership::current()->where('group_id', $group->id)->where('contact_id', $person->id)->count())->toBe(1);
});

it('keeps the names of current groups side by side unique in the database, top-level ones too', function () {
    $first = Group::factory()->create(['name' => 'Garden', 'parent_id' => null]);
    expect(fn () => Group::factory()->create(['name' => 'Garden', 'parent_id' => null]))->toThrow(UniqueConstraintViolationException::class);

    // Within another group the name is free, and a withdrawn group frees it.
    Group::factory()->create(['name' => 'Garden', 'parent_id' => Group::factory()->create(['name' => 'Land'])->id]);
    $first->withdraw('Typed twice');
    Group::factory()->create(['name' => 'Garden', 'parent_id' => null]);
    expect(Group::current()->where('name', 'Garden')->count())->toBe(2);
});

it('answers a name taken at the same moment with the ordinary message', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]));
    $kind = array_key_first(Group::KINDS);
    // The other request's group is added between this request's check and its insert.
    Group::creating(function (Group $g) use ($kind) {
        if ($g->name === 'Bees' && ! Group::query()->where('name', 'Bees')->exists()) {
            DB::table('groups')->insert(['kind' => $kind, 'name' => 'Bees', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $this->post('/register/groups', ['name' => 'Bees', 'kind' => $kind])
        ->assertSessionHasErrors(['name' => 'Another current group there already has that name.']);
});

it('reads the household again under its lock, so a withdrawn one takes nobody in', function () {
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2016-01-01');
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    $stale = Household::query()->findOrFail($household->id);
    $household->withdraw('Added by mistake');

    expect(fn () => app(Moves::class)->moveIn($stale, ['contact_id' => Contact::factory()->create()->id, 'role' => 'tenant', 'moved_in' => '2027-01-10'], false))
        ->toThrow(ModelNotFoundException::class);
    expect(Occupancy::count())->toBe(0);
});

it('locks the person moving in before checking their stays elsewhere', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]));
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2016-01-01');
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    $person = Contact::factory()->create();

    $sql = ilQueries(fn () => $this->post("/register/households/{$household->id}/move-in", ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2027-01-10'])->assertSessionHasNoErrors());
    ilLockedFirst($sql, 'contacts', 'occupancies');
});

it('locks the lot before an owner adds a new person by email', function () {
    $owner = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    $lot = Lot::factory()->create();
    Household::factory()->create(['lot_id' => $lot->id]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2020-01-01']);
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2016-01-01');

    $sql = ilQueries(fn () => $this->actingAs($owner)->post("/my-lots/{$lot->id}/tenants", ['email' => 'new@example.test', 'first_name' => 'New', 'last_name' => 'Person', 'role' => 'tenant', 'moved_in' => '2027-01-15'])->assertRedirect());
    ilLockedFirst($sql, 'lots', 'contacts');
});
