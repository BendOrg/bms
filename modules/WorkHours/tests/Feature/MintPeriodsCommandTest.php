<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Modules\Core\Console\NightlyWaiting;
use Modules\WorkHours\Models\WhPeriod;
use Tests\Support\PolicyFixture;
use Tests\Support\WorkHoursRulesFixture;

// Before the first Work Contributions version is in effect the job waits: it says so, is logged and shown on
// the Admin pages, and ends without an error, so the nightly failure mail is not sent (#337). This test used to
// expect a failure.
it('waits, without failing, while no Work Contributions version exists', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 00:15'));
    Log::spy();

    $this->artisan('wh:mint-periods')
        ->expectsOutputToContain('Waiting for the first Work Contributions Policy')
        ->assertSuccessful();

    expect(WhPeriod::count())->toBe(0)
        ->and(NightlyWaiting::all())->toHaveKey('wh:mint-periods');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'wh:mint-periods'))->once();
});

it('waits while the first version is accepted but not yet in effect', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 00:15'));
    WorkHoursRulesFixture::save([], '2027-07-01');

    $this->artisan('wh:mint-periods')->assertSuccessful();

    expect(WhPeriod::count())->toBe(0)
        ->and(NightlyWaiting::all())->toHaveKey('wh:mint-periods');
});

it('still fails when a version is in effect but a setting is missing', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 00:15'));
    PolicyFixture::accept('work-contributions', ['wh.period_starts' => '1,7'], '2026-01-01');

    $this->artisan('wh:mint-periods')
        ->expectsOutputToContain("'wh.period_months'")
        ->assertFailed();

    expect(NightlyWaiting::all())->not->toHaveKey('wh:mint-periods');
});

it('stops showing the wait once it has run', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 00:15'));
    $this->artisan('wh:mint-periods')->assertSuccessful();
    WorkHoursRulesFixture::save();

    $this->artisan('wh:mint-periods')->assertSuccessful();

    expect(WhPeriod::count())->toBeGreaterThan(0)
        ->and(NightlyWaiting::all())->not->toHaveKey('wh:mint-periods');
});
