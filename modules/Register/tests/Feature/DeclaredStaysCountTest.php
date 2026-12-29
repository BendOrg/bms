<?php

use Carbon\CarbonImmutable;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingRegistry;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Contacts\Connection;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\OwnStays;
use Tests\Support\PolicyFixture;

// What a stay a resident declares themselves counts for, as the BMS Application policy says (#180): at once,
// or only once an officer has confirmed it. A confirmed stay, or one an officer entered, always counts.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    $this->lot = Lot::factory()->create(['lot_no' => '7']);
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
    $this->other = Household::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => '8'])->id, 'label' => '8a']);
});

function dscPolicy(?string $counts): void
{
    StarterGroups::ensureAll();
    $values = ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7',
        'core.leaving_grace_days' => '0', 'register.stay_max_months' => '6'];
    if ($counts !== null) {
        $values['register.declared_stays_count'] = $counts;
    }
    PolicyFixture::accept('bms-application', $values, '2026-01-01');
}

function dscResident(): Contact
{
    return Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
}

/** A stay at the household from 1 January, declared by the person themselves unless $declared is false. */
function dscStay(Contact $person, Household $household, bool $declared = true, string $until = '2027-04-01'): Occupancy
{
    return Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'visitor',
        'moved_in' => '2027-01-01', 'expected_until' => $until, 'self_declared' => $declared]);
}

/** Someone whose home here ended on 1 December 2026. */
function dscLeaver(Household $household): Contact
{
    $person = dscResident();
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant',
        'moved_in' => '2020-01-01', 'moved_out' => '2026-12-01']);

    return $person;
}

it('defines the setting in the BMS Application policy, as a choice of at_once or once_confirmed', function () {
    $def = app(SettingRegistry::class)->find(OwnStays::COUNTS_SETTING);

    expect($def->policy)->toBe('bms-application')
        ->and($def->kind)->toBe('choice')
        ->and($def->choices)->toBe(['at_once', 'once_confirmed'])
        ->and($def->help)->toContain('at_once')->and($def->help)->toContain('once_confirmed')
        ->and(($def->check)('at_once', '2027-01-01'))->toBeNull()
        ->and(($def->check)('once_confirmed', '2027-01-01'))->toBeNull()
        ->and(($def->check)('', '2027-01-01'))->not->toBeNull()
        ->and(($def->check)('sometimes', '2027-01-01'))->not->toBeNull();
});

// 1. Keeping a log-in connected.

it('keeps a log-in connected through a declared stay only when declared stays count at once', function (string $counts, bool $connected) {
    dscPolicy($counts);
    $person = dscLeaver($this->household);
    dscStay($person, $this->other);
    $today = CarbonImmutable::parse('2027-01-20');

    expect(Connection::endedOn($person, $today, app(PolicySettings::class))?->toDateString())->toBe($connected ? null : '2026-11-30')
        ->and(Connection::never(dscStayOnly($this->other), $today, app(PolicySettings::class)))->toBe(! $connected);
})->with(['at_once' => ['at_once', true], 'once_confirmed' => ['once_confirmed', false]]);

/** Someone whose only record is a declared stay. */
function dscStayOnly(Household $household): Contact
{
    $person = dscResident();
    dscStay($person, $household);

    return $person;
}

it('keeps a log-in connected through a confirmed stay, or one an officer entered, whatever the setting', function (string $counts) {
    dscPolicy($counts);
    $person = dscLeaver($this->household);
    dscStay($person, $this->other, declared: false);

    expect(Connection::endedOn($person, CarbonImmutable::parse('2027-01-20'), app(PolicySettings::class)))->toBeNull();
})->with(['at_once', 'once_confirmed']);

it('makes a leaver whose only stay is unconfirmed a leaving user when stays count once confirmed', function (string $counts, LoginKind $kind) {
    dscPolicy($counts);
    $person = dscLeaver($this->household);
    dscStay($person, $this->other);

    $this->artisan('register:leavers')->assertExitCode(0);

    expect($person->fresh()->login)->toBe($kind);
})->with(['at_once' => ['at_once', LoginKind::User], 'once_confirmed' => ['once_confirmed', LoginKind::LeavingUser]]);

it('stops the leavers job with a clear message when a declared stay is on the register and the setting is missing or blank', function (?string $counts) {
    dscPolicy($counts);
    $person = dscLeaver($this->household);
    dscStay($person, $this->other);

    expect(fn () => $this->artisan('register:leavers'))->toThrow('register.declared_stays_count');
    expect($person->fresh()->login)->toBe(LoginKind::User);
})->with(['missing' => null, 'blank' => '']);

it('does not need the setting while nobody has a declared stay', function () {
    dscPolicy(null);
    $person = dscLeaver($this->household);
    dscStay($person, $this->other, declared: false);

    expect(Connection::endedOn($person, CarbonImmutable::parse('2027-01-20'), app(PolicySettings::class)))->toBeNull();
    $this->artisan('register:leavers')->assertExitCode(0);
});

// 2. Declaring again.

it('refuses a new declaration while an unconfirmed one runs only when stays count once confirmed', function (string $counts, bool $allowed) {
    dscPolicy($counts);
    $me = dscResident();
    dscStay($me, $this->other);

    $response = $this->actingAs($me)->postJson('/me/stays', ['household_id' => $this->household->id, 'role' => 'visitor', 'expected_until' => '2027-03-01']);

    if ($allowed) {
        $response->assertRedirect('/me');
        expect(Occupancy::count())->toBe(2);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors(['household_id' => 'not yet confirmed']);
        expect(Occupancy::count())->toBe(1);
    }
})->with(['at_once' => ['at_once', true], 'once_confirmed' => ['once_confirmed', false]]);

it('lets a resident declare again once their earlier stay is confirmed or ended, whatever the setting', function (string $counts) {
    dscPolicy($counts);
    $me = dscResident();
    dscStay($me, $this->other, declared: false);
    $ended = dscStay($me, $this->other);
    $ended->moved_out = '2027-01-15';
    $ended->save();

    $this->actingAs($me)->postJson('/me/stays', ['household_id' => $this->household->id, 'role' => 'visitor', 'expected_until' => '2027-03-01'])
        ->assertRedirect('/me');
    expect(Occupancy::count())->toBe(3);
})->with(['at_once', 'once_confirmed']);

it('says a new declaration waits for an officer when stays count once confirmed', function () {
    dscPolicy('once_confirmed');
    $this->actingAs(dscResident())->post('/me/stays', ['household_id' => $this->household->id, 'role' => 'visitor', 'expected_until' => '2027-03-01'])
        ->assertRedirect('/me')->assertSessionHas('status', fn ($s) => str_contains($s, 'confirm'));
});

it('refuses a second declaration with a clear message while the setting is missing', function () {
    dscPolicy(null);
    $me = dscResident();
    dscStay($me, $this->other);

    $this->actingAs($me)->postJson('/me/stays', ['household_id' => $this->household->id, 'role' => 'visitor', 'expected_until' => '2027-03-01'])
        ->assertUnprocessable()->assertJsonValidationErrors(['household_id' => 'not set up yet']);
});

// 3. Being a housemate.

it('makes a declared stayer a housemate, both ways, only when declared stays count at once', function (string $counts, bool $mates) {
    dscPolicy($counts);
    $resident = dscResident();
    Occupancy::factory()->create(['contact_id' => $resident->id, 'household_id' => $this->household->id, 'role' => 'owner', 'moved_in' => '2020-01-01']);
    $stayer = dscResident();
    dscStay($stayer, $this->household);
    $day = CarbonImmutable::parse('2027-01-20');
    $reader = app(RegisterReader::class);

    $theirs = $reader->housemateIds($stayer->id, $day);
    $mine = $reader->housemateIds($resident->id, $day);
    sort($theirs);
    sort($mine);

    expect($theirs)->toBe($mates ? [$resident->id, $stayer->id] : [])
        ->and($mine)->toBe($mates ? [$resident->id, $stayer->id] : [$resident->id]);
})->with(['at_once' => ['at_once', true], 'once_confirmed' => ['once_confirmed', false]]);

it('makes a confirmed stayer a housemate whatever the setting', function (string $counts) {
    dscPolicy($counts);
    $resident = dscResident();
    Occupancy::factory()->create(['contact_id' => $resident->id, 'household_id' => $this->household->id, 'role' => 'owner', 'moved_in' => '2020-01-01']);
    $stayer = dscResident();
    dscStay($stayer, $this->household, declared: false);

    $ids = app(RegisterReader::class)->housemateIds($stayer->id, CarbonImmutable::parse('2027-01-20'));
    sort($ids);

    expect($ids)->toBe([$resident->id, $stayer->id]);
})->with(['at_once', 'once_confirmed']);

it('stops with a clear message when housemates depend on a declared stay and the setting is missing', function () {
    dscPolicy(null);
    $stayer = dscResident();
    dscStay($stayer, $this->household);

    expect(fn () => app(RegisterReader::class)->housemateIds($stayer->id, CarbonImmutable::parse('2027-01-20')))
        ->toThrow('register.declared_stays_count');
});

// Bringing the setting into existing versions.

it('brings the setting into the existing versions blank, and seeds at_once for a new BMS', function () {
    $old = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3'], '2016-07-01');
    $migration = require base_path('modules/Register/database/migrations/'.dscMigrationFile());

    $migration->up();

    expect($old->values()['register.declared_stays_count'])->toBe('')
        ->and(PolicySeeding::values('bms-application')['register.declared_stays_count'])->toBe('at_once');
    $migration->up();
    expect(PolicyVersionSetting::query()->where('policy_version_id', $old->id)->where('setting_key', 'register.declared_stays_count')->count())->toBe(1)
        ->and(PolicyVersion::query()->count())->toBe(1);
});

function dscMigrationFile(): string
{
    $files = glob(base_path('modules/Register/database/migrations/*_add_declared_stays_count_setting.php'));

    return basename($files[0] ?? 'missing_add_declared_stays_count_setting.php');
}

it('makes a stay past its expected end a housemate of nobody (#440)', function () {
    dscPolicy('at_once');
    $home = dscResident();
    Occupancy::factory()->create(['contact_id' => $home->id, 'household_id' => $this->household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $visitor = dscResident();
    dscStay($visitor, $this->household, until: '2027-01-19');
    $reader = app(RegisterReader::class);

    // The last day still counts; the day after, nobody has ended the stay, and it grants nothing.
    expect($reader->housemateIds($visitor->id, CarbonImmutable::parse('2027-01-19')))->toContain($home->id)
        ->and($reader->housemateIds($visitor->id, CarbonImmutable::parse('2027-01-20')))->not->toContain($home->id)
        ->and($reader->housemateIds($home->id, CarbonImmutable::parse('2027-01-20')))->toBe([$home->id]);
});
