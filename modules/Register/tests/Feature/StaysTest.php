<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingRegistry;
use Modules\Register\Contacts\Connection;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\WhoLivesWhere;
use Tests\Support\PolicyFixture;

// One definition of a stay, stays that end at their expected end, and stays people record themselves (#180).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->lot = Lot::factory()->create(['lot_no' => '7']);
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
});

function stStayMonths(string $months = '6'): void
{
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '', 'core.leaving_grace_days' => '7', 'register.stay_max_months' => $months, 'register.declared_stays_count' => 'at_once'], '2026-01-01');
}

function stResident(): Contact
{
    return Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
}

it('tells a stay from a home the same way in the model and in the scopes', function (string $role, ?string $until, bool $stay) {
    $occupancy = Occupancy::factory()->create(['contact_id' => Contact::factory()->create()->id, 'household_id' => $this->household->id,
        'role' => $role, 'moved_in' => '2026-01-01', 'expected_until' => $until]);

    expect($occupancy->isStay())->toBe($stay)
        ->and(Occupancy::query()->stays()->whereKey($occupancy->id)->exists())->toBe($stay)
        ->and(Occupancy::query()->homes()->whereKey($occupancy->id)->exists())->toBe(! $stay);
})->with([
    ['owner', null, false], ['owner', '2027-06-01', false],
    ['tenant', null, false], ['family', '2027-06-01', false],
    ['visitor', null, true], ['visitor', '2027-06-01', true],
    ['house_sitter', '2027-06-01', true],
    ['other', null, false], ['other', '2027-06-01', true],
]);

it('never takes an "other" stay with an expected end for a Bend home', function () {
    $person = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $this->household->id, 'role' => 'other', 'moved_in' => '2027-01-01', 'expected_until' => '2027-03-01']);
    expect(Occupancy::bendHomesOf([$person->id])->all())->toBe([]);

    $home = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $home->id, 'household_id' => $this->household->id, 'role' => 'other', 'moved_in' => '2027-01-01']);
    expect(Occupancy::bendHomesOf([$home->id])->all())->toBe([$home->id => 'Lot 7, 7a']);
});

it('marks an "other" stay as a stay in the lot list, but not an "other" home', function () {
    $officer = Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]);
    $staying = Contact::factory()->create(['first_name' => 'Stella', 'last_name' => 'Stayer']);
    $living = Contact::factory()->create(['first_name' => 'Linus', 'last_name' => 'Liver']);
    Occupancy::factory()->create(['contact_id' => $staying->id, 'household_id' => $this->household->id, 'role' => 'other', 'moved_in' => '2027-01-01', 'expected_until' => '2027-03-01']);
    Occupancy::factory()->create(['contact_id' => $living->id, 'household_id' => $this->household->id, 'role' => 'other', 'moved_in' => '2027-01-01']);

    $html = $this->actingAs($officer)->get('/register')->assertOk()->getContent();

    expect($html)->toMatch('#Stella Stayer</a> <span[^>]*>other</span>#')
        ->and($html)->not->toMatch('#Linus Liver</a> <span#');
});

it('records a stay of your own as self-declared, for the Admin Team to check, and it opens no lot page', function (string $role) {
    stStayMonths();
    $me = stResident();

    $this->actingAs($me)->post('/me/stays', ['household_id' => $this->household->id, 'role' => $role, 'expected_until' => '2027-03-01'])
        ->assertRedirect('/me')->assertSessionHasNoErrors();

    $stay = Occupancy::sole();
    expect($stay->self_declared)->toBeTrue()
        ->and(app(WhoLivesWhere::class)->visibleLotIds($me))->toBe([])
        ->and(Gate::forUser($me)->allows('see-lot', $this->lot))->toBeFalse()
        ->and(Occupancy::bendHomesOf([$me->id])->all())->toBe([]);
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertForbidden();

    $change = OwnerChange::sole();
    expect($change->kind)->toBe('declared_stay')
        ->and($change->owner_contact_id)->toBe($me->id)
        ->and($change->contact_id)->toBe($me->id)
        ->and($change->occupancy_id)->toBe($stay->id)
        ->and($change->household_id)->toBe($this->household->id)
        ->and($change->lot_id)->toBe($this->lot->id);

    $this->actingAs(Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]))
        ->get('/owner-changes')->assertOk()->assertSee('Recorded their own stay')->assertSee(Occupancy::ROLES[$role]);
})->with(['visitor', 'house_sitter', 'other']);

it('still opens the lot page for a stay the owner or the Admin Team recorded, until its expected end', function () {
    $sitter = stResident();
    Occupancy::factory()->create(['contact_id' => $sitter->id, 'household_id' => $this->household->id, 'role' => 'house_sitter', 'moved_in' => '2027-01-10', 'expected_until' => '2027-01-31']);

    expect(app(WhoLivesWhere::class)->visibleLotIds($sitter))->toBe([$this->lot->id]);

    $this->travelTo(CarbonImmutable::parse('2027-01-31 10:00', 'Australia/Sydney'));
    expect(app(WhoLivesWhere::class)->visibleLotIds($sitter))->toBe([$this->lot->id]);

    $this->travelTo(CarbonImmutable::parse('2027-02-01 10:00', 'Australia/Sydney'));
    expect(app(WhoLivesWhere::class)->visibleLotIds($sitter))->toBe([])
        ->and(Gate::forUser($sitter)->allows('see-lot', $this->lot))->toBeFalse();
});

it('keeps an owner or a tenant with an expected end on the lot after that date', function () {
    $tenant = stResident();
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => $this->household->id, 'role' => 'tenant', 'moved_in' => '2026-01-01', 'expected_until' => '2027-01-01']);

    expect(app(WhoLivesWhere::class)->visibleLotIds($tenant))->toBe([$this->lot->id])
        ->and(Connection::endedOn($tenant, CarbonImmutable::parse('2027-06-01'), app(PolicySettings::class)))->toBeNull();
});

it('ends a stay at its expected end for the leavers job, whoever recorded it and whatever its role', function (string $role) {
    $person = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $this->household->id, 'role' => $role, 'moved_in' => '2026-11-01', 'expected_until' => '2026-12-15']);

    expect(Connection::endedOn($person, CarbonImmutable::parse('2026-12-15'), app(PolicySettings::class)))->toBeNull()
        ->and(Connection::endedOn($person, CarbonImmutable::parse('2026-12-16'), app(PolicySettings::class))?->toDateString())->toBe('2026-12-15');
})->with(['visitor', 'house_sitter', 'other']);

it('ends a stay at its move-out when that comes before the expected end', function () {
    $person = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $this->household->id, 'role' => 'other', 'moved_in' => '2026-11-01', 'moved_out' => '2026-11-20', 'expected_until' => '2099-01-01']);

    expect(Connection::endedOn($person, CarbonImmutable::parse('2026-12-16'), app(PolicySettings::class))?->toDateString())->toBe('2026-11-19');
});

it('refuses a stay of your own that runs past the months the policy allows', function () {
    stStayMonths('6');
    $me = stResident();
    $this->actingAs($me);

    $this->postJson('/me/stays', ['household_id' => $this->household->id, 'role' => 'other', 'expected_until' => '2099-01-01'])
        ->assertUnprocessable()->assertJsonValidationErrors(['expected_until' => 'at most 6 months ahead, to 2027-07-20']);
    $this->postJson('/me/stays', ['household_id' => $this->household->id, 'role' => 'other', 'expected_until' => '2027-07-21'])
        ->assertUnprocessable()->assertJsonValidationErrors('expected_until');
    expect(Occupancy::count())->toBe(0)->and(OwnerChange::count())->toBe(0);

    $this->postJson('/me/stays', ['household_id' => $this->household->id, 'role' => 'other', 'expected_until' => '2027-07-20'])->assertRedirect('/me');
    expect(Occupancy::count())->toBe(1);
});

it('refuses a stay of your own while the policy sets no limit, and never guesses one', function (?string $months) {
    if ($months !== null) {
        stStayMonths($months);
    }
    $this->actingAs(stResident())
        ->postJson('/me/stays', ['household_id' => $this->household->id, 'role' => 'visitor', 'expected_until' => '2027-01-25'])
        ->assertUnprocessable()->assertJsonValidationErrors(['expected_until' => 'not set up yet']);
    expect(Occupancy::count())->toBe(0);
})->with(['no setting' => null, 'blank' => '']);

it('checks the stay limit as whole months from 1 to 60', function () {
    $check = app(SettingRegistry::class)->find('register.stay_max_months')->check;

    expect($check('6', '2027-01-01'))->toBeNull()
        ->and($check('60', '2027-01-01'))->toBeNull()
        ->and($check('', '2027-01-01'))->not->toBeNull()
        ->and($check('0', '2027-01-01'))->not->toBeNull()
        ->and($check('61', '2027-01-01'))->not->toBeNull()
        ->and($check('2.5', '2027-01-01'))->not->toBeNull();
});

it('lets an owner of the lot still see it beside a stay of their own', function () {
    stStayMonths();
    $owner = stResident();
    LotOwner::factory()->create(['lot_id' => $this->lot->id, 'contact_id' => $owner->id, 'owned_from' => '2020-01-01']);

    $this->actingAs($owner)->post('/me/stays', ['household_id' => $this->household->id, 'role' => 'visitor', 'expected_until' => '2027-02-01'])->assertSessionHasNoErrors();

    expect(app(WhoLivesWhere::class)->visibleLotIds($owner))->toBe([$this->lot->id]);
});

it('confirms a stay you recorded yourself when another officer marks it checked, and it then opens the lot page', function () {
    stStayMonths();
    $me = stResident();
    $this->actingAs($me)->post('/me/stays', ['household_id' => $this->household->id, 'role' => 'house_sitter', 'expected_until' => '2027-03-01'])->assertSessionHasNoErrors();
    $change = OwnerChange::sole();

    $officer = Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]);
    $this->actingAs($officer)->get('/owner-changes')->assertOk()->assertSee('Confirm the stay');
    $this->post("/owner-changes/{$change->id}/checked")->assertRedirect('/owner-changes');

    expect(Occupancy::sole()->self_declared)->toBeFalse()
        ->and($change->fresh()->checked_at)->not->toBeNull()
        ->and(app(WhoLivesWhere::class)->visibleLotIds($me))->toBe([$this->lot->id]);
    expect(AuditEntry::query()->where('subject_type', Occupancy::sole()->getMorphClass())->where('subject_id', Occupancy::sole()->id)->where('action', 'update')->exists())->toBeTrue();
});

it('confirms nothing when the declared stay was withdrawn before it was checked', function () {
    stStayMonths();
    $me = stResident();
    $this->actingAs($me)->post('/me/stays', ['household_id' => $this->household->id, 'role' => 'visitor', 'expected_until' => '2027-03-01'])->assertSessionHasNoErrors();
    Occupancy::sole()->withdraw('Not staying there');

    $officer = Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]);
    $this->actingAs($officer)->post('/owner-changes/'.OwnerChange::sole()->id.'/checked')->assertRedirect('/owner-changes');

    expect(Occupancy::sole()->self_declared)->toBeTrue()
        ->and(OwnerChange::sole()->checked_at)->not->toBeNull();
});
