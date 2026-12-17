<?php

use Carbon\CarbonImmutable;
use Modules\Core\Support\BendDate;
use Tests\TestCase;

uses(TestCase::class);

it('gives today at Bend, not in UTC', function () {
    // 14:30 UTC on 2 March is already 3 March in Sydney (AEDT, UTC+11).
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-03-02 14:30', 'UTC'));

    expect(BendDate::todayString())->toBe('2027-03-03')
        ->and(BendDate::today()->format('Y-m-d H:i e'))->toBe('2027-03-03 00:00 Australia/Sydney')
        ->and(BendDate::now()->format('Y-m-d H:i'))->toBe('2027-03-03 01:30');

    CarbonImmutable::setTestNow();
});

it('gives the start of a day and the day of a moment at Bend', function () {
    expect(BendDate::startOf('2027-03-03')->format('Y-m-d H:i:s e'))->toBe('2027-03-03 00:00:00 Australia/Sydney')
        ->and(BendDate::dayOf(CarbonImmutable::parse('2027-03-02 14:30', 'UTC')))->toBe('2027-03-03')
        ->and(BendDate::local(CarbonImmutable::parse('2027-03-02 14:30', 'UTC'))->format('Y-m-d H:i e'))->toBe('2027-03-03 01:30 Australia/Sydney');
});

it('refuses a date that is not Y-m-d', function () {
    BendDate::startOf('3/3/2027');
})->throws(InvalidArgumentException::class);

it('accepts the app time zone when it is Bend\'s', function () {
    BendDate::checkAppTimezone('Australia/Sydney');
    expect(config('app.timezone'))->toBe(BendDate::TIMEZONE);
});

it('stops clearly when the app time zone is another', function () {
    BendDate::checkAppTimezone('UTC');
})->throws(RuntimeException::class, "The app time zone is 'UTC', but BMS works in Australia/Sydney");
