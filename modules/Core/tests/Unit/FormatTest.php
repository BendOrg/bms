<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;
use Modules\Core\Pages\Format;
use Modules\Core\Values\Hours;
use Tests\TestCase;

uses(TestCase::class);

it('writes dates the house way', function () {
    $day = CarbonImmutable::parse('2027-03-03', config('app.timezone'));

    expect(Format::date($day))->toBe('3 Mar 2027')
        ->and(Format::dateLong($day))->toBe('3 March 2027')
        ->and(Format::dayMonth($day))->toBe('3 March')
        ->and(Format::weekdayDayMonth($day))->toBe('Wednesday 3 March')
        ->and(Format::dayMonth(null))->toBeNull()
        ->and(Format::date(null))->toBeNull()
        ->and(Format::dateLong(null))->toBeNull();
});

it('writes a moment in the site time zone', function () {
    $utc = CarbonImmutable::parse('2027-03-03 03:15:00', 'UTC');

    expect(Format::dateTime($utc))->toBe($utc->timezone(config('app.timezone'))->format('j M Y, g:i a'))
        ->and(Format::dateTime(CarbonImmutable::parse('2027-03-03 14:05', config('app.timezone'))))->toBe('3 Mar 2027, 2:05 pm')
        ->and(Format::dateTime(null))->toBeNull();
});

it('writes hours, numbers, counts and money', function () {
    expect(Format::hours(2.0))->toBe('2')
        ->and(Format::hours(2.5))->toBe('2.5')
        ->and(Format::hours(2.25))->toBe('2.25')
        ->and(Format::hours(1234.5))->toBe('1234.5')
        ->and(Format::number(0.5))->toBe('0.5')
        ->and(Format::count(1, 'hour'))->toBe('1 hour')
        ->and(Format::count(2.5, 'hour'))->toBe('2.5 hours')
        ->and(Format::count(3, 'job'))->toBe('3 jobs')
        ->and(Format::money(1234.5))->toBe('$1,234.50')
        ->and(Format::money(0))->toBe('$0.00');
});

it('offers the formats as Blade directives', function () {
    $day = CarbonImmutable::parse('2027-03-03 14:05', config('app.timezone'));

    expect(Blade::render('@date($d)|@dateLong($d)|@dayMonth($d)|@weekdayDayMonth($d)|@datetime($d)|@date(null)|@hours(2.5)|@number(0.25)|@money(12)', ['d' => $day]))
        ->toBe('3 Mar 2027|3 March 2027|3 March|Wednesday 3 March|3 Mar 2027, 2:05 pm||2.5|0.25|$12.00');
});

it('writes an open end and the day of a moment in Bend', function () {
    $utc = CarbonImmutable::parse('2027-03-03 20:00:00', 'UTC');

    expect(Format::date(null, 'now'))->toBe('now')
        ->and(Format::localDate($utc))->toBe('4 Mar 2027')
        ->and(Format::localDateLong($utc))->toBe('4 March 2027')
        ->and(Format::localDate(null))->toBeNull()
        ->and(Blade::render("@date(null, 'now')|@localDate(\$m)|@localDateLong(\$m)|@count(2, 'hour')", ['m' => $utc]))
        ->toBe('now|4 Mar 2027|4 March 2027|2 hours');
});

it('rounds hours to whole hours the commercial way, a half going up (#415)', function () {
    expect(Format::wholeHours(Hours::of(28475)))->toBe('285')
        ->and(Format::wholeHours(Hours::of(250)))->toBe('3')
        ->and(Format::wholeHours(Hours::of(249)))->toBe('2')
        ->and(Format::wholeHours(Hours::of(-250)))->toBe('-3')
        ->and(Format::wholeHours(106475.0 / 100))->toBe('1065')
        ->and(Format::wholeHours(0.0))->toBe('0')
        ->and(Format::wholeHours(null))->toBeNull();
});
