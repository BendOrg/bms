<?php

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Policies\AddSettingToVersions;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Privacy\Removals;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingRegistry;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney')));

function frKeepYears(string $years): void
{
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => $years], '2016-07-01');
}

/** A confirmed request for the person, by two made-up officers. */
function frConfirmed(Contact $person): RemovalRequest
{
    $removals = app(Removals::class);
    $preparer = Contact::factory()->inGroup('admin-team')->create();
    $confirmer = Contact::factory()->inGroup('admin-team')->create();
    $request = $removals->ask($person, $person, 'on_page');
    $removals->prepare($request, $preparer);
    test()->actingAs($confirmer);
    $removals->confirm($request, $confirmer);

    return $request->fresh();
}

/** Sends the log to a file of its own for the test, and gives its path. */
function frLogFile(): string
{
    $path = storage_path('logs/made-up-'.Str::random(12).'.log');
    config(['logging.channels.made_up' => ['driver' => 'single', 'path' => $path, 'level' => 'debug'], 'logging.default' => 'made_up']);
    test()->beforeApplicationDestroyed(fn () => @unlink($path));

    return $path;
}

function frSettled(RemovalRequest $request): void
{
    $finance = Contact::factory()->inGroup('finance-team')->create();
    test()->actingAs($finance);
    app(Removals::class)->billsSettled($request, $finance, 'Paid in full');
}

/** Someone who owned a lot until the day given and received its invoices. */
function frFormerOwner(string $ownedTo = '2020-06-30'): Contact
{
    $person = Contact::factory()->create(['first_name' => 'Ottilie', 'last_name' => 'Made-up']);
    LotOwner::factory()->create(['contact_id' => $person->id, 'owned_from' => '2015-01-01', 'owned_to' => $ownedTo, 'receives_invoice' => true]);

    return $person;
}

/** A family member who received a household's bills and has moved out. */
function frFormerResident(): Contact
{
    $person = Contact::factory()->create(['first_name' => 'Fenella', 'last_name' => 'Made-up']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2020-01-01', 'moved_out' => '2026-06-01', 'receives_bills' => true]);

    return $person;
}

it('finishes a request once bills are settled and the keeping period passed', function () {
    frKeepYears('7');
    $person = frFormerOwner('2020-06-30');
    $request = frConfirmed($person);
    expect($request->status)->toBe('waiting')->and($request->roll_until->toDateString())->toBe('2027-06-30');

    frSettled($request);
    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('waiting')->and($person->fresh()->first_name)->toBe('Ottilie');

    $this->travelTo(CarbonImmutable::parse('2027-06-30 10:00', 'Australia/Sydney'));
    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('waiting');

    $this->travelTo(CarbonImmutable::parse('2027-07-01 10:00', 'Australia/Sydney'));
    $this->artisan('core:finish-removals')->expectsOutput('1 removal request was finished.')->assertExitCode(0);
    $person->refresh();
    expect($request->fresh()->status)->toBe('done')
        ->and($request->fresh()->rest_wiped_at)->not->toBeNull()
        ->and($person->isRemoved())->toBeTrue()
        ->and($person->first_name)->toBeNull()
        ->and($person->email)->toBeNull()
        ->and($person->name)->toBe("Removed person {$person->id}");
});

it('waits for the statement even when the keeping period passed', function () {
    frKeepYears('1');
    $request = frConfirmed(frFormerOwner('2020-06-30'));

    $this->artisan('core:finish-removals')->assertExitCode(0);

    expect($request->fresh()->status)->toBe('waiting');
});

it('reports a blank keeping period and leaves roll data alone', function () {
    frKeepYears('');
    $owner = frFormerOwner();
    $ownerRequest = frConfirmed($owner);
    $resident = frFormerResident();
    $residentRequest = frConfirmed($resident);
    frSettled($ownerRequest);
    frSettled($residentRequest);
    expect($ownerRequest->fresh()->roll_until)->toBeNull();

    $this->artisan('core:finish-removals')
        ->expectsOutput("Policy setting 'core.roll_keep_years' is not set: roll data of 1 removal requests waits.")
        ->assertExitCode(1);

    expect($residentRequest->fresh()->status)->toBe('done')
        ->and($resident->fresh()->isRemoved())->toBeTrue()
        ->and($ownerRequest->fresh()->status)->toBe('waiting')
        ->and($owner->fresh()->first_name)->toBe('Ottilie')
        ->and($owner->fresh()->phone)->toBeNull();
});

it('runs every night at half past one', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains($event->command, 'core:finish-removals'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('30 1 * * *');
});

it('seeds the keeping period as 7', function () {
    PolicySeeding::seed('bms-application');

    expect(PolicySeeding::VALUES['bms-application']['core.roll_keep_years'])->toBe('7')
        ->and(app(PolicySettings::class)->get('core.roll_keep_years', '2027-01-20'))->toBe('7');
});

it('adds a blank keeping period to existing versions', function () {
    $first = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => ''], '2016-07-01');
    $second = PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6', 'core.groups_not_leaving' => ''], '2020-01-01');

    expect(app(AddSettingToVersions::class)('core.roll_keep_years', ''))->toBe(2)
        ->and($first->values())->toBe(['core.groups_not_leaving' => '', 'core.leaving_user_months' => '3', 'core.roll_keep_years' => ''])
        ->and($second->values()['core.roll_keep_years'])->toBe('')
        ->and(app(AddSettingToVersions::class)('core.roll_keep_years', ''))->toBe(0);
});

it('reports a request that fails, finishes the others and exits 1', function () {
    frKeepYears('7');
    $first = frConfirmed(frFormerResident());
    $second = frConfirmed(frFormerResident());
    frSettled($first);
    frSettled($second);

    app()->instance(Removals::class, new class(app(PersonalDataRegistry::class), app(PolicySettings::class), $first->id) extends Removals
    {
        public function __construct(PersonalDataRegistry $registry, PolicySettings $settings, private int $failOn)
        {
            parent::__construct($registry, $settings);
        }

        public function finishRest(RemovalRequest $r): void
        {
            if ($r->id === $this->failOn) {
                throw new RuntimeException('Made-up failure naming Fenella');
            }
            parent::finishRest($r);
        }
    });

    $log = frLogFile();

    $this->artisan('core:finish-removals')
        ->expectsOutput("Removal request #{$first->id} could not be finished: RuntimeException")
        ->doesntExpectOutputToContain('Made-up failure')
        ->expectsOutput('1 removal request was finished.')
        ->assertExitCode(1);

    expect($first->fresh()->status)->toBe('waiting')->and($second->fresh()->status)->toBe('done');
    $written = (string) file_get_contents($log);
    expect($written)->toContain('Removal request could not be finished')
        ->and($written)->toContain('"request":'.$first->id)
        ->and($written)->toContain('RuntimeException')
        ->and($written)->not->toContain('Made-up failure')
        ->and($written)->not->toContain('Fenella');
});

it('writes the missing keeping period to the log too', function () {
    frKeepYears('');
    frConfirmed(frFormerOwner());
    $log = frLogFile();

    $this->artisan('core:finish-removals')->assertExitCode(1);

    expect((string) file_get_contents($log))->toContain("Policy setting 'core.roll_keep_years' is not set: roll data of 1 removal requests waits.");
});

it('logs a failed query without its values', function () {
    $log = frLogFile();

    try {
        DB::select('select * from made_up_missing_table where first_name = ?', ['Fenella Secretname']);
    } catch (QueryException $e) {
        report($e);
    }

    $written = (string) file_get_contents($log);
    expect($written)->toContain('A database query failed')
        ->and($written)->toContain('made_up_missing_table where first_name = ?')
        ->and($written)->not->toContain('Secretname');
});

it('waits longer when the keeping period is raised after confirmation', function () {
    frKeepYears('1');
    $request = frConfirmed(frFormerOwner('2020-06-30'));
    expect($request->roll_until->toDateString())->toBe('2021-06-30');
    frSettled($request);
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '10'], '2027-01-15');

    $this->artisan('core:finish-removals')->expectsOutput('0 removal requests were finished.')->assertExitCode(0);

    expect($request->fresh()->status)->toBe('waiting')
        ->and($request->fresh()->roll_until->toDateString())->toBe('2030-06-30');
});

it('keeps the later end when the keeping period is lowered after confirmation', function () {
    frKeepYears('7');
    $request = frConfirmed(frFormerOwner('2019-06-30'));
    expect($request->roll_until->toDateString())->toBe('2026-06-30');
    // Made-up: the stored end was later than the setting gives now.
    $request->roll_until = '2027-06-30';
    $request->save();
    frSettled($request);

    $this->artisan('core:finish-removals')->assertExitCode(0);

    expect($request->fresh()->status)->toBe('waiting')->and($request->fresh()->roll_until->toDateString())->toBe('2027-06-30');
});

it('takes only a blank or a whole number of years from 1 to 100 as the keeping period', function () {
    $check = app(SettingRegistry::class)->find('core.roll_keep_years')->check;

    foreach (['', '1', '7', '100'] as $fine) {
        expect($check($fine, '2027-01-01'))->toBeNull();
    }
    foreach (['0', '101', '7.5', '-3', 'seven', '1e2', '007000', ' 7x'] as $wrong) {
        expect($check($wrong, '2027-01-01'))->toBe('Give a whole number of years from 1 to 100, or leave it empty.');
    }
});
