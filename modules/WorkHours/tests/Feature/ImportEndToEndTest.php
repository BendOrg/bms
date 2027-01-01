<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\OldBmsFixture;
use Tests\Support\WorkHoursRulesFixture;

// The whole import through the bms:import command, with every module's importer as the providers
// register them: the one place the real command and the real registry run together (ruling R3).

beforeEach(function () {
    // The import runs after the old BMS closed its last full half-year: July to December 2026 is still open.
    $this->travelTo('2026-12-28 10:00:00');
    Mail::fake();
    Queue::fake();
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes'], '2016-07-01');
    $this->admin = Contact::factory()->systemAdmin()->create(['email' => 'admin@example.test']);
    StarterGroups::ensure(StarterGroups::RESIDENTS);
    $this->folder = OldBmsFixture::folder();
});

/** @return array<string, mixed> */
function ie2eOptions(string $folder, bool $check = false): array
{
    $options = ['folder' => $folder, '--as' => 'admin@example.test', '--access-group' => StarterGroups::RESIDENTS];

    return $check ? $options + ['--check' => true] : $options;
}

/** @return array<string, int> */
function ie2eCounts(): array
{
    return [
        'contacts' => Contact::query()->count(),
        'lots' => Lot::query()->count(),
        'households' => Household::query()->count(),
        'owners' => LotOwner::query()->count(),
        'occupancies' => Occupancy::query()->count(),
        'groups' => Group::query()->count(),
        'projects' => Project::query()->count(),
        'tasks' => Task::query()->count(),
        'entries' => Entry::query()->count(),
        'exemptions' => Exemption::query()->count(),
        'bills' => PeriodBill::query()->count(),
        'periods' => DB::table('wh_periods')->count(),
        'audit' => AuditEntry::query()->count(),
    ];
}

it('checks, then writes, imports everything and sends nothing', function () {
    $this->artisan('bms:import', ie2eOptions($this->folder, check: true))
        ->expectsOutputToContain('The check found no problems. Nothing was written.')
        ->assertSuccessful();

    $this->artisan('bms:import', ie2eOptions($this->folder))
        ->expectsOutputToContain('The import finished.')
        ->assertSuccessful();

    // The admin and the six old users who are not group users; nobody is made twice.
    expect(ie2eCounts())->toMatchArray([
        'contacts' => 7, 'lots' => 3, 'households' => 4, 'owners' => 5, 'occupancies' => 5,
        'groups' => 5, 'projects' => 5, 'tasks' => 17, 'entries' => 20, 'exemptions' => 1, 'bills' => 2,
    ]);
    expect(PeriodBill::query()->orderBy('period_start')->get()->map(fn (PeriodBill $b) => $b->period_start->toDateString())->all())
        ->toBe(['2016-07-01', '2017-01-01']);

    // The current residents and owners with an email can log in, in the named group; nobody else can.
    $withLogIn = Contact::query()->where('login', LoginKind::User->value)->orderBy('email')->pluck('email')->all();
    expect($withLogIn)->toBe(['anna.made@example.test', 'ben.made@example.test', 'cara.tenant@example.test']);
    expect(Contact::query()->whereNotNull('invited_at')->exists())->toBeFalse();

    // The run is named in the trail as the admin's, start and finish.
    $started = AuditEntry::query()->where('action', 'old_bms_import_started')->sole();
    $finished = AuditEntry::query()->where('action', 'old_bms_import_finished')->sole();
    expect($started->user_id)->toBe($this->admin->id)
        ->and($finished->summary)->toContain('work entries: 20');

    Mail::assertNothingOutgoing();
    Queue::assertNothingPushed();
});

it('leaves no contact, no wh_periods row and no audit entry after the check alone', function () {
    $before = ie2eCounts();

    $this->artisan('bms:import', ie2eOptions($this->folder, check: true))->assertSuccessful();

    expect(ie2eCounts())->toBe($before);
    Mail::assertNothingOutgoing();
    Queue::assertNothingPushed();
});

it('refuses a second run with the register-not-empty problem and writes nothing', function () {
    $this->artisan('bms:import', ie2eOptions($this->folder))->assertSuccessful();
    $after = ie2eCounts();

    $this->artisan('bms:import', ie2eOptions($this->folder))
        ->expectsOutputToContain('The register is not empty: it already holds lots, owners or occupancies. The import needs an empty register.')
        ->expectsOutputToContain('The check found problems, so nothing was imported.')
        ->assertFailed();

    expect(ie2eCounts())->toBe($after);
});

it('shows an imported resident their 2017 entries in My hours, and the tenant theirs', function () {
    $this->artisan('bms:import', ie2eOptions($this->folder))->assertSuccessful();
    $anna = Contact::query()->where('email', 'anna.made@example.test')->sole();
    $cara = Contact::query()->where('email', 'cara.tenant@example.test')->sole();

    // An imported resident checks their details first, like anyone who has not yet confirmed them.
    $this->actingAs($anna)->get('/work-hours?period=2017-01-01')->assertRedirect('/me');
    foreach ([$anna, $cara] as $person) {
        $person->details_confirmed_at = now();
        $person->save();
    }

    $this->actingAs($anna)->get('/work-hours?period=2017-01-01')
        ->assertOk()
        ->assertSee('Fence mending')
        ->assertSee('General meeting')
        // Filed under the 2017 period in the old BMS, but done in 2016: it counts where its date falls.
        ->assertDontSee('Filed under the wrong period')
        ->assertDontSee('Weeding the front beds');

    $this->actingAs($cara)->get('/work-hours?period=2026-07-01')
        ->assertOk()
        ->assertSee('Orchard mulching')
        ->assertSee('Helped a neighbour');
});
