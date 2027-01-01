<?php

use Carbon\CarbonImmutable;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Import\OldImportConversion;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Models\WhPeriod;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Tasks\TaskStatus;
use Tests\Support\WorkHoursRulesFixture;

/* The one-off conversion of what the old import wrote, without a wipe (#454). */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00', 'Australia/Sydney'));
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes'], '2020-01-01');
    $this->admin = Contact::factory()->systemAdmin()->create(['email' => 'admin@example.test']);
    AuditTrail::record('core', 'old_bms_import_started', 'Made-up start.');

    // An organisation the old BMS kept as a person, with two lots, and a resident on each.
    $this->org = Contact::factory()->inGroup('residents')->create(['first_name' => 'Made-up Housing', 'last_name' => null, 'email' => 'housing@example.test']);
    foreach (['3', '4'] as $no) {
        $lot = Lot::factory()->create(['lot_no' => $no]);
        LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $this->org->id, 'owned_from' => '2016-01-01', 'receives_invoice' => true]);
        $household = Household::factory()->create(['lot_id' => $lot->id]);
        $this->{"tenant{$no}"} = Contact::factory()->inGroup('residents')->create(['first_name' => "Tenant{$no}", 'last_name' => 'Example']);
        Occupancy::factory()->create(['contact_id' => $this->{"tenant{$no}"}->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2016-01-01']);
    }
    $this->project = Project::factory()->create(['name' => 'General']);
    $this->general = Task::factory()->create(['project_id' => $this->project->id, 'name' => 'General', 'added_by' => $this->admin->id]);
    $this->weeding = coiEntry($this->tenant3, '2020-03-01', 30, 'Weeding the beds');
    $this->again = coiEntry($this->tenant4, '2020-09-01', 2, ' weeding  the beds. ');
    $this->blank = coiEntry($this->tenant3, '2020-09-02', 3, null);
    $calendar = app(PeriodCalendar::class);
    foreach (['2020-01-01', '2020-07-01'] as $start) {
        app(BilledPeriods::class)->markWithLiveFigures($this->admin, $calendar->containing($start));
    }
    AuditTrail::record('core', 'old_bms_import_finished', 'Made-up end.');
    $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00', 'Australia/Sydney'));
});

function coiEntry(Contact $worker, string $day, float $hours, ?string $note): Entry
{
    return Entry::factory()->create(['worker_contact_id' => $worker->id, 'credit_contact_id' => $worker->id, 'task_id' => test()->general->id,
        'work_date' => $day, 'hours' => $hours, 'note' => $note]);
}

function coiRun(array $more = [])
{
    return test()->artisan('wh:convert-old-import', $more + ['--old-rate' => '20', '--new-rate-from' => '2020-07-01', '--deal-for' => test()->org->id, '--as' => 'admin@example.test']);
}

function coiConvert(): void
{
    coiRun()->expectsConfirmation('Convert now?', 'yes')->expectsOutputToContain('The conversion finished.')->assertSuccessful();
}

it('names a finished task after each description, and leaves the hours, days and people as they are', function () {
    coiConvert();

    $task = $this->weeding->fresh()->task;
    expect($task->name)->toBe('Weeding the beds')
        ->and($task->status)->toBe(TaskStatus::Closed)
        ->and($task->added_by)->toBe($this->tenant3->id)
        ->and($this->again->fresh()->task_id)->toBe($task->id)
        ->and($this->blank->fresh()->task->name)->toBe('No description')
        ->and($this->weeding->fresh()->hours)->toBe(30.0)
        ->and($this->weeding->fresh()->worker_contact_id)->toBe($this->tenant3->id)
        ->and($this->general->fresh()->withdrawn_at)->not->toBeNull()
        ->and(Task::query()->whereNull('withdrawn_at')->count())->toBe(2);
});

it('leaves hours recorded since the import, and their task', function () {
    $since = coiEntry($this->tenant3, '2026-12-30', 1, 'Typed in by a reviewer');

    coiConvert();

    expect($since->fresh()->task_id)->toBe($this->general->id)
        ->and($this->general->fresh()->withdrawn_at)->toBeNull()
        ->and($this->weeding->fresh()->task_id)->not->toBe($this->general->id);
});

it('makes the owner an organisation with the deal from the first period', function () {
    coiConvert();

    $org = $this->org->fresh();
    expect($org->isOrganisation())->toBeTrue()
        ->and($org->organisation_name)->toBe('Made-up Housing')
        ->and($org->hasLogin())->toBeFalse()
        ->and($org->email)->toBe('housing@example.test');
    $deal = OrgDeal::query()->current()->where('contact_id', $org->id)->sole();
    expect($deal->from_date->toDateString())->toBe('2020-01-01')->and($deal->pools)->toBeTrue();
});

it('puts every stored period under the right version and bills it again at its own rate', function () {
    coiConvert();

    $settings = app(PolicySettings::class);
    expect($settings->get('wh.rate_per_hour', '2020-01-01'))->toBe('20')
        ->and($settings->get('wh.rate_per_hour', '2020-07-01'))->toBe('25')
        ->and($settings->get('wh.org_billing', '2026-07-01'))->toBe('all_hours')
        ->and(PolicyVersion::query()->where('status', 'accepted')->where('in_effect_from', '2020-01-01')->count())->toBe(1);
    foreach (WhPeriod::query()->get() as $period) {
        expect((int) $period->policy_version_id)->toBe($settings->versionInForce('work-contributions', $period->starts_on->toDateString())->id);
    }

    // Two households, 20 hours each: all of them are paid for, at the rate of the day.
    $bills = PeriodBill::query()->current()->orderBy('period_start')->get();
    expect($bills)->toHaveCount(2)
        ->and($bills[0]->amount)->toBe(800.0)
        ->and($bills[1]->amount)->toBe(1000.0)
        ->and(PeriodBill::query()->whereNotNull('withdrawn_at')->count())->toBe(2);
});

it('changes nothing when it runs a second time', function () {
    coiConvert();
    $last = (int) AuditEntry::query()->max('seq');

    coiConvert();

    // Only its own start.
    expect(AuditEntry::query()->where('seq', '>', $last)->pluck('action')->all())->toBe([OldImportConversion::STARTED]);
});

it('finishes a run that was cut off after some hours had moved and the marks were withdrawn', function () {
    coiConvert();
    // As if the run had stopped half way: one entry back on a General task, one mark not made again.
    $half = Task::factory()->create(['project_id' => $this->project->id, 'name' => 'General', 'added_by' => $this->admin->id]);
    $half->forceFill(['created_at' => $this->general->created_at])->save();
    $this->again->fresh()->forceFill(['task_id' => $half->id])->save();
    PeriodBill::query()->current()->where('period_start', '2020-07-01')->sole()->withdraw('Replaced by the conversion of the old import (#454)');

    coiConvert();

    expect($this->again->fresh()->task_id)->toBe($this->weeding->fresh()->task_id)
        ->and(PeriodBill::query()->current()->count())->toBe(2);
});

it('gives the deal to an organisation somebody set up by hand already', function () {
    $this->org->forceFill(['login' => 'none', 'organisation_name' => 'Set up by hand', 'first_name' => null])->save();
    OrgDeal::factory()->create(['contact_id' => $this->org->id, 'from_date' => '2026-07-01', 'pools' => true]);

    coiConvert();

    expect($this->org->fresh()->organisation_name)->toBe('Set up by hand')
        ->and(OrgDeal::query()->current()->where('contact_id', $this->org->id)->orderBy('from_date')->get()->map(fn ($d) => $d->from_date->toDateString())->all())->toBe(['2020-01-01', '2026-07-01']);
});

it('leaves a mark somebody withdrew alone', function () {
    PeriodBill::query()->current()->where('period_start', '2020-07-01')->sole()->withdraw('Made-up: billed too early');

    coiConvert();

    expect(PeriodBill::query()->current()->sole()->period_start->toDateString())->toBe('2020-01-01');
});

it('writes nothing with --check, or after a no', function () {
    $last = (int) AuditEntry::query()->max('seq');

    coiRun(['--check' => true])->expectsOutputToContain('Imported entries on tasks called General: 3 (on 1 tasks)')
        ->expectsOutputToContain('Nothing was written.')->assertSuccessful();
    coiRun()->expectsConfirmation('Convert now?', 'no')->assertSuccessful();

    expect((int) AuditEntry::query()->max('seq'))->toBe($last);
});

it('asks which organisation has the deal when no number is given', function () {
    $name = "Made-up Housing (number {$this->org->id})";

    $this->artisan('wh:convert-old-import', ['--old-rate' => '20', '--new-rate-from' => '2020-07-01', '--as' => 'admin@example.test', '--check' => true])
        ->expectsChoice('Which organisation pays for all hours and shares them between its households?', $name, [$name])
        ->expectsOutputToContain("Shares its households' hours from the first period: Made-up Housing")->assertSuccessful();
});

it('refuses production, an open staging site, and a database without an import', function () {
    $last = (int) AuditEntry::query()->max('seq');
    $this->app['env'] = 'production';
    coiRun()->expectsOutputToContain('does not run in the production environment')->assertFailed();
    $this->app['env'] = 'staging';
    coiRun()->expectsOutputToContain('The site is open.')->assertFailed();
    $this->app['env'] = 'testing';
    coiRun(['--deal-for' => $this->tenant3->id])->expectsOutputToContain('Give the number of the organisation')->assertFailed();

    expect((int) AuditEntry::query()->max('seq'))->toBe($last)
        ->and(fn () => WhPeriod::query()->first()->forceFill(['policy_version_id' => 999])->save())->toThrow(LogicException::class);
});
