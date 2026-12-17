<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Privacy\Removals;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Tests\Support\PolicyFixture;
use Tests\Support\RemovalFixture;

// Core's nightly core:finish-removals with the roll data Register keeps (#142: moved from Core's FinishRemovalsTest).

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney')));

/** Someone who owned a lot until the day given and received its invoices. */
function frrFormerOwner(string $ownedTo = '2020-06-30'): Contact
{
    $person = Contact::factory()->create(['first_name' => 'Ottilie', 'last_name' => 'Made-up']);
    LotOwner::factory()->create(['contact_id' => $person->id, 'owned_from' => '2015-01-01', 'owned_to' => $ownedTo, 'receives_invoice' => true]);

    return $person;
}

/** A family member who received a household's bills and has moved out. */
function frrFormerResident(): Contact
{
    $person = Contact::factory()->create(['first_name' => 'Fenella', 'last_name' => 'Made-up']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2020-01-01', 'moved_out' => '2026-06-01', 'receives_bills' => true]);

    return $person;
}

it('finishes a request once bills are settled and the keeping period passed', function () {
    RemovalFixture::keepYears('7');
    $person = frrFormerOwner('2020-06-30');
    $request = RemovalFixture::confirmed($person);
    expect($request->status)->toBe('waiting')->and($request->roll_until->toDateString())->toBe('2027-06-30');

    RemovalFixture::settled($request);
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
    RemovalFixture::keepYears('1');
    $request = RemovalFixture::confirmed(frrFormerOwner('2020-06-30'));

    $this->artisan('core:finish-removals')->assertExitCode(0);

    expect($request->fresh()->status)->toBe('waiting');
});

it('reports a blank keeping period and leaves roll data alone', function () {
    RemovalFixture::keepYears('');
    $owner = frrFormerOwner();
    $ownerRequest = RemovalFixture::confirmed($owner);
    $resident = frrFormerResident();
    $residentRequest = RemovalFixture::confirmed($resident);
    RemovalFixture::settled($ownerRequest);
    RemovalFixture::settled($residentRequest);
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

it('reports a request that fails, finishes the others and exits 1', function () {
    RemovalFixture::keepYears('7');
    $first = RemovalFixture::confirmed(frrFormerResident());
    $second = RemovalFixture::confirmed(frrFormerResident());
    RemovalFixture::settled($first);
    RemovalFixture::settled($second);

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

    $log = RemovalFixture::logFile();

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
    RemovalFixture::keepYears('');
    RemovalFixture::confirmed(frrFormerOwner());
    $log = RemovalFixture::logFile();

    $this->artisan('core:finish-removals')->assertExitCode(1);

    expect((string) file_get_contents($log))->toContain("Policy setting 'core.roll_keep_years' is not set: roll data of 1 removal requests waits.");
});

it('waits longer when the keeping period is raised after confirmation', function () {
    RemovalFixture::keepYears('1');
    $request = RemovalFixture::confirmed(frrFormerOwner('2020-06-30'));
    expect($request->roll_until->toDateString())->toBe('2021-06-30');
    RemovalFixture::settled($request);
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '10'], '2027-01-15');

    $this->artisan('core:finish-removals')->expectsOutput('0 removal requests were finished.')->assertExitCode(0);

    expect($request->fresh()->status)->toBe('waiting')
        ->and($request->fresh()->roll_until->toDateString())->toBe('2030-06-30');
});

it('keeps the later end when the keeping period is lowered after confirmation', function () {
    RemovalFixture::keepYears('7');
    $request = RemovalFixture::confirmed(frrFormerOwner('2019-06-30'));
    expect($request->roll_until->toDateString())->toBe('2026-06-30');
    // Made-up: the stored end was later than the setting gives now.
    $request->roll_until = '2027-06-30';
    $request->save();
    RemovalFixture::settled($request);

    $this->artisan('core:finish-removals')->assertExitCode(0);

    expect($request->fresh()->status)->toBe('waiting')->and($request->fresh()->roll_until->toDateString())->toBe('2027-06-30');
});
