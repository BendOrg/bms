<?php

use Modules\Core\Pages\Format;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;

it('holds hours as whole hundredths', function () {
    expect(Hours::fromFloat(2.5)->hundredths)->toBe(250)
        ->and(Hours::fromFloat(1.005)->hundredths)->toBe(101)
        ->and(Hours::fromFloat(-0.125)->hundredths)->toBe(-13)
        ->and(Hours::fromString('12.50')->hundredths)->toBe(1250)
        ->and(Hours::fromString('7')->hundredths)->toBe(700)
        ->and(Hours::fromString('-3.5')->hundredths)->toBe(-350)
        ->and(Hours::of(1234)->toFloat())->toBe(12.34);
});

it('refuses hours that are not a decimal with two places at most', function (string $text) {
    Hours::fromString($text);
})->with(['', 'abc', '1.234', '1,5'])->throws(UnexpectedValueException::class);

it('adds, subtracts and compares hours exactly', function () {
    $a = Hours::fromFloat(0.1);
    $b = Hours::fromFloat(0.2);

    expect($a->plus($b)->equals(Hours::fromFloat(0.3)))->toBeTrue()
        ->and($a->minus($b)->hundredths)->toBe(-10)
        ->and($a->minus($b)->atLeastZero()->isZero())->toBeTrue()
        ->and($b->greaterThan($a))->toBeTrue()
        ->and($a->min($b))->toEqual($a)
        ->and($a->max($b))->toEqual($b)
        ->and(Hours::sum([$a, $b, $a])->hundredths)->toBe(40)
        ->and(Hours::sum([])->isZero())->toBeTrue()
        ->and($a->isPositive())->toBeTrue()
        ->and($a->compare($b))->toBe(-1);
});

it('takes a share of hours, rounding half away from zero once', function () {
    // 24 h × 90 of 181 days = 11.9337… h
    expect(Hours::fromFloat(24)->share(90, 181)->hundredths)->toBe(1193)
        // 0.25 h × 1/2 = 0.125 h, half rounds up
        ->and(Hours::of(25)->share(1, 2)->hundredths)->toBe(13)
        ->and(Hours::of(-25)->share(1, 2)->hundredths)->toBe(-13)
        ->and(Hours::of(1200)->times(3)->hundredths)->toBe(3600);
});

it('prices hours at a rate in whole cents, rounding once', function () {
    // 1.25 h at $25.50 = $31.875 → $31.88
    expect(Hours::fromFloat(1.25)->atRate(Money::fromString('25.50'))->cents)->toBe(3188)
        ->and(Hours::fromFloat(3.33)->atRate(Money::fromString('0.01'))->cents)->toBe(3)
        ->and(Hours::fromFloat(6)->atRate(Money::fromString('25'))->cents)->toBe(15000);
});

it('holds money as whole cents', function () {
    expect(Money::fromFloat(31.875)->cents)->toBe(3188)
        ->and(Money::fromString('1234.5')->cents)->toBe(123450)
        ->and(Money::of(150)->plus(Money::of(25))->minus(Money::of(5))->cents)->toBe(170)
        ->and(Money::sum([Money::of(1), Money::of(2)])->cents)->toBe(3)
        ->and(Money::of(170)->toFloat())->toBe(1.7)
        ->and(Money::zero()->isPositive())->toBeFalse()
        ->and(Money::of(3)->equals(Money::of(3)))->toBeTrue();
});

it('formats the value objects as it formats numbers', function () {
    expect(Format::hours(Hours::of(250)))->toBe('2.5')
        ->and(Format::hours(Hours::of(-75)))->toBe('-0.75')
        ->and(Format::number(Hours::of(1200)))->toBe('12')
        ->and(Format::count(Hours::of(100), 'hour'))->toBe('1 hour')
        ->and(Format::money(Money::of(123450)))->toBe('$1,234.50')
        ->and(Format::number(Money::of(2550)))->toBe('25.5');
});
