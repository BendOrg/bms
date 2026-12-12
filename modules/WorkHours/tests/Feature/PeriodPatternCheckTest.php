<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Policies\PolicyRegistry;
use Modules\WorkHours\Settings\WorkHoursSettings;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

function patternCheck(string $months, string $starts, string $from, ?PolicyVersion $inForce, bool $isFirst = false): ?string
{
    return WorkHoursSettings::draftCheck()(['wh.period_months' => $months, 'wh.period_starts' => $starts], $from, $inForce, $isFirst);
}

function sixMonthVersion(): PolicyVersion
{
    return PolicyFixture::accept('work-contributions', ['wh.period_months' => '6', 'wh.period_starts' => '1,7'], '2016-07-01');
}

it('passes six months with starts 1,7', function () {
    expect(patternCheck('6', '1,7', '2027-03-15', sixMonthVersion()))->toBeNull();
});

it('refuses six months with starts 1,4', function () {
    expect(patternCheck('6', '1,4', '2027-01-01', null))->not->toBeNull();
});

it('refuses starts that are not evenly spaced, repeated, or out of range', function (string $months, string $starts) {
    expect(patternCheck($months, $starts, '2027-01-01', null))->not->toBeNull();
})->with([['6', '1,5'], ['6', '1,1,7,7'], ['3', '1,7'], ['6', '0,6'], ['6', '']]);

it('refuses a length that does not divide the year', function (string $months) {
    expect(patternCheck($months, '1,7', '2027-01-01', null))->not->toBeNull();
})->with(['5', '0', 'abc', '']);

it('passes twelve months with start 1', function () {
    expect(patternCheck('12', '1', '2027-01-01', null))->toBeNull();
});

it('lets six months become three from a date that starts a period under both patterns', function () {
    $old = sixMonthVersion();

    expect(patternCheck('3', '1,4,7,10', '2027-07-01', $old))->toBeNull();
});

it('refuses that change from a date inside a six-month period', function () {
    $old = sixMonthVersion();

    expect(patternCheck('3', '1,4,7,10', '2027-04-01', $old))->toContain('first day of a period');
});

it('refuses a pattern change dated on or before the latest stored period start', function () {
    $old = sixMonthVersion();
    app()->bind(Modules\WorkHours\Obligations\LatestPeriodStart::class, fn () => new class extends Modules\WorkHours\Obligations\LatestPeriodStart
    {
        public function __invoke(): ?string
        {
            return '2027-07-01';
        }
    });

    expect(patternCheck('3', '1,4,7,10', '2027-07-01', $old))->toContain('latest period')
        ->and(patternCheck('3', '1,4,7,10', '2028-01-01', $old))->toBeNull();
});

it('leaves an unchanged pattern free to start on any date', function () {
    expect(patternCheck('6', '1,7', '2027-03-15', sixMonthVersion()))->toBeNull();
});

it('refuses a first version that does not start on a period start, and passes one that does', function () {
    expect(patternCheck('6', '1,7', '2016-11-19', null, true))->toContain('first day of a period')
        ->and(patternCheck('6', '1,7', '2016-07-01', null, true))->toBeNull();
});

it('is wired to the Work Contributions Policy', function () {
    expect(app(PolicyRegistry::class)->find('work-contributions')->draftCheck)->not->toBeNull();
});
