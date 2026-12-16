<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Models\WhPeriod;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodMinter;
use Modules\WorkHours\Obligations\PeriodTooFarAhead;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\tests\Feature\RulesFixture;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    RulesFixture::save();
});

function firstWcVersion(): PolicyVersion
{
    return PolicyVersion::query()->where('in_effect_from', '2016-07-01')->firstOrFail();
}

it('stores the period containing today with the version in force on its start', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));

    $period = app(PeriodCalendar::class)->containing('2027-02-10');

    expect($period->id)->not->toBeNull()
        ->and($period->versionId)->toBe(firstWcVersion()->id)
        ->and($period->start->toDateString())->toBe('2027-01-01')
        ->and($period->end->toDateString())->toBe('2027-06-30');

    $row = WhPeriod::query()->sole();
    expect($row->starts_on->toDateString())->toBe('2027-01-01')
        ->and($row->ends_on->toDateString())->toBe('2027-06-30')
        ->and($row->policy_version_id)->toBe(firstWcVersion()->id);
});

it('keeps a running period on its own version when a later version changes the hours', function () {
    PolicyFixture::change('work-contributions', ['wh.hours_per_period' => '18'], '2027-03-01');
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
    $calendar = app(PeriodCalendar::class);
    $settings = app(PolicySettings::class);

    $january = $calendar->containing('2027-02-10');
    // A page that asks after 1 March still reads the version the period was minted with.
    $this->travelTo(CarbonImmutable::parse('2027-04-02 09:00'));
    expect(WorkHoursRules::forPeriod($calendar->fromKey('2027-01-01'), $settings)->hoursPerPeriod->toFloat())->toBe(20.0)
        ->and(WorkHoursRules::forPeriod($january, $settings)->hoursPerPeriod->toFloat())->toBe(20.0);

    $this->travelTo(CarbonImmutable::parse('2027-07-01 09:00'));
    $july = $calendar->containing('2027-07-01');
    expect($july->id)->not->toBeNull()
        ->and(WorkHoursRules::forPeriod($july, $settings)->hoursPerPeriod->toFloat())->toBe(18.0);
});

it('follows a change of pattern from a period boundary, going forward and going back', function () {
    PolicyFixture::change('work-contributions', ['wh.period_months' => '3', 'wh.period_starts' => '1,4,7,10'], '2027-07-01');

    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
    $first = app(PeriodCalendar::class)->containing('2027-02-10');
    expect([$first->key(), $first->end->toDateString()])->toBe(['2027-01-01', '2027-06-30']);

    $this->travelTo(CarbonImmutable::parse('2027-08-15 09:00'));
    $calendar = app(PeriodCalendar::class);
    $july = $calendar->containing('2027-08-15');
    expect([$july->key(), $july->end->toDateString()])->toBe(['2027-07-01', '2027-09-30'])
        ->and($calendar->previous($july)->key())->toBe('2027-01-01')
        ->and($calendar->next($july)->key())->toBe('2027-10-01')
        ->and($calendar->next($july)->id)->toBeNull();
});

it('works the earlier periods out backwards when the later one was stored first', function () {
    PolicyFixture::change('work-contributions', ['wh.period_months' => '3', 'wh.period_starts' => '1,4,7,10'], '2027-07-01');
    $this->travelTo(CarbonImmutable::parse('2027-08-15 09:00'));
    $calendar = app(PeriodCalendar::class);

    $july = $calendar->containing('2027-08-15');
    $january = $calendar->previous($july);

    expect([$january->key(), $january->end->toDateString()])->toBe(['2027-01-01', '2027-06-30'])
        ->and($january->id)->not->toBeNull()
        ->and($january->versionId)->toBe(firstWcVersion()->id)
        ->and($calendar->previous($january)->key())->toBe('2026-07-01');
});

it('has no period before the first version', function () {
    $this->travelTo(CarbonImmutable::parse('2016-08-10 09:00'));
    $calendar = app(PeriodCalendar::class);

    $first = $calendar->containing('2016-08-10');

    expect($first->key())->toBe('2016-07-01')
        ->and($calendar->previous($first))->toBeNull()
        ->and(fn () => $calendar->fromKey('2016-01-01'))->toThrow(NotFoundHttpException::class);
});

it('refuses hours dated before the first version', function () {
    $this->travelTo(CarbonImmutable::parse('2016-07-05 09:00'));
    $user = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    $task = Task::factory()->approved()->create();

    $this->actingAs($user)
        ->post('/work-hours/record', ['task_id' => $task->id, 'work_date' => '2016-06-30', 'hours' => '2', 'note' => 'Made-up'])
        ->assertSessionHasErrors(['work_date' => 'No Work Contributions Policy was in force on 30 June 2016.']);
});

it('leaves a stored period alone when a later version is withdrawn', function () {
    $later = PolicyFixture::change('work-contributions', ['wh.hours_per_period' => '18'], '2027-07-01');
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
    $calendar = app(PeriodCalendar::class);
    $period = $calendar->containing('2027-02-10');

    $later->status = PolicyVersion::WITHDRAWN;
    $later->status_reason = 'Made-up reversal';
    $later->save();

    $again = $calendar->containing('2027-02-10');
    expect($again->versionId)->toBe($period->versionId)
        ->and(WhPeriod::query()->sole()->policy_version_id)->toBe(firstWcVersion()->id)
        ->and(WorkHoursRules::forPeriod($again, app(PolicySettings::class))->hoursPerPeriod->toFloat())->toBe(20.0);
});

it('mints a period once however often it is asked for, with BMS as the actor', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
    $this->actingAs(Contact::factory()->inGroup('residents')->create());
    $minter = app(PeriodMinter::class);

    $one = $minter->periodFor(CarbonImmutable::parse('2027-02-10'));
    $two = $minter->periodFor(CarbonImmutable::parse('2027-03-01'));

    $entries = AuditEntry::query()->where('subject_type', (new WhPeriod)->getMorphClass())->get();
    expect($two->id)->toBe($one->id)
        ->and(WhPeriod::count())->toBe(1)
        ->and($entries)->toHaveCount(1)
        ->and($entries->first()->user_id)->toBeNull()
        ->and($entries->first()->actorShown())->toBeNull()
        ->and($entries->first()->module)->toBe('workhours');
});

it('gives a period after today without storing it', function () {
    PolicyFixture::change('work-contributions', ['wh.hours_per_period' => '18'], '2027-07-01');
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));

    $future = app(PeriodCalendar::class)->containing('2027-08-01');

    expect($future->id)->toBeNull()
        ->and($future->key())->toBe('2027-07-01')
        ->and(WorkHoursRules::forPeriod($future, app(PolicySettings::class))->hoursPerPeriod->toFloat())->toBe(18.0)
        ->and(WhPeriod::query()->where('starts_on', '2027-07-01')->exists())->toBeFalse();
});

it('mints today\'s period from the nightly command', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 00:15'));

    $this->artisan('wh:mint-periods')->assertSuccessful();

    expect(WhPeriod::query()->where('starts_on', '2027-01-01')->exists())->toBeTrue();
});

it('names the version on the period page', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
    $treasurer = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);

    $this->actingAs($treasurer)->get('/work-hours/periods/2027-01-01')
        ->assertOk()
        ->assertSee('Work Contributions Policy, version 1, in effect from 1 July 2016')
        ->assertSee('/policies/work-contributions/versions/1');
});

it('names the policy by its current title on the period page', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
    $treasurer = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);
    $policy = firstWcVersion()->policy;
    $policy->title = 'Made-up Work Policy';
    $policy->save();

    $this->actingAs($treasurer)->get('/work-hours/periods/2027-01-01')
        ->assertOk()
        ->assertSee('Made-up Work Policy, version 1, in effect from 1 July 2016')
        ->assertDontSee('Work Contributions Policy, version 1');
});

it('shows no previous link on the first period', function () {
    $this->travelTo(CarbonImmutable::parse('2016-08-10 09:00'));
    $treasurer = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);

    $this->actingAs($treasurer)->get('/work-hours/periods/2016-07-01')
        ->assertOk()
        ->assertDontSee('/work-hours/periods/2016-01-01');
    $this->actingAs($treasurer)->get('/work-hours')
        ->assertOk()
        ->assertDontSee('period=2016-01-01');
});

it('has no period more than 24 months ahead, and answers that quickly', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
    $calendar = app(PeriodCalendar::class);

    $started = microtime(true);
    expect(fn () => $calendar->fromKey('2037-01-01'))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $calendar->containing('9999-01-01'))->toThrow(PeriodTooFarAhead::class, 'at most 24 months ahead')
        ->and(microtime(true) - $started)->toBeLessThan(2.0);

    $next = $calendar->next($calendar->containing('2027-02-10'));
    expect($next->key())->toBe('2027-07-01')->and($next->id)->toBeNull();
});

it('answers 404 for a period page far ahead', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
    $treasurer = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);

    $this->actingAs($treasurer)->get('/work-hours/periods/9999-01-01')->assertNotFound();
});

it('makes no promise about Policies on a page that a policy version cannot mend', function () {
    Route::middleware('web')->get('/test-no-period', fn () => throw new NoPeriodBefore('Made-up: no period yet.'));

    $this->get('/test-no-period')
        ->assertStatus(503)
        ->assertSee('There is no work-hours period yet')
        ->assertDontSee('Officers enter policy versions')
        ->assertDontSee('this page will work');
});
