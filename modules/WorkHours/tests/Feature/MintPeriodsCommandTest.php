<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\WorkHours\Models\WhPeriod;

uses(RefreshDatabase::class);

it('fails with one line and stores nothing while no Work Contributions version exists', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 00:15'));

    $this->artisan('wh:mint-periods')
        ->expectsOutputToContain("No policy setting 'wh.period_months' in force on 2027-02-10.")
        ->assertFailed();

    expect(WhPeriod::count())->toBe(0);
});
