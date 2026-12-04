<?php

use Carbon\CarbonImmutable;
use Modules\WorkHours\Obligations\Days;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\tests\Unit\FactsBuilder;

function halfYear(): FactsBuilder
{
    return FactsBuilder::period('2026-07-01', '2026-12-31');
}

/**
 * @param  array<string, mixed>  $rules
 */
function calculator(array $rules = []): ObligationCalculator
{
    return new ObligationCalculator(FactsBuilder::rules($rules));
}

/**
 * @return array{CarbonImmutable, CarbonImmutable}
 */
function range2026(string $from, string $to): array
{
    return [CarbonImmutable::parse("2026-{$from}"), CarbonImmutable::parse("2026-{$to}")];
}

it('counts overlapping, separate and back-to-back days once', function () {
    expect(Days::union([range2026('07-01', '07-10'), range2026('07-05', '07-20')]))->toBe(20)
        ->and(Days::union([range2026('07-01', '07-10'), range2026('07-15', '07-20')]))->toBe(16)
        ->and(Days::union([range2026('07-01', '07-10'), range2026('07-11', '07-20')]))->toBe(20)
        ->and(Days::union([]))->toBe(0);
});

it('owes the full hours for a tenant all period', function () {
    $f = halfYear()->person(1)->stay(1, 10, 'tenant', '2020-01-01')->build();

    $owed = calculator()->owed($f, 1);

    expect($owed->hours)->toBe(24.0)
        ->and($owed->days)->toBe(184)
        ->and($owed->notes)->toBe([]);
});

it('owes from the day a person turns 18', function () {
    $f = halfYear()->person(1, '2008-10-20')->stay(1, 10, 'family', '2008-10-20')->build();

    $owed = calculator()->owed($f, 1);

    expect($owed->hours)->toBe(9.52)
        ->and($owed->days)->toBe(73)
        ->and($owed->notes)->toContain('turns 18 on 20 Oct 2026')
        ->and(implode(' ', $owed->notes))->not->toContain('part of the period');
});

it('uses the adult age from the rules in the notes', function () {
    $f = halfYear()->person(1, '2010-10-20')->stay(1, 10, 'family', '2010-10-20')->build();

    $owed = calculator(['adultAge' => 16])->owed($f, 1);

    expect($owed->notes)->toContain('turns 16 on 20 Oct 2026');

    $child = halfYear()->person(2, '2015-03-01')->stay(2, 10, 'family', '2015-03-01')->build();
    expect(calculator(['adultAge' => 16])->owed($child, 2)->notes)->toBe(['under 16 (listed under their carer)']);
});

it('owes nothing for a child', function () {
    $f = halfYear()->person(1, '2015-03-01')->stay(1, 10, 'family', '2015-03-01')->build();

    $owed = calculator()->owed($f, 1);

    expect($owed->hours)->toBe(0.0)
        ->and($owed->days)->toBe(0)
        ->and($owed->notes)->toBe(['under 18 (listed under their carer)']);
});

it('counts a person with no birthdate as an adult', function () {
    $f = halfYear()->person(1, null)->stay(1, 10, 'owner', '2020-01-01')->build();

    $owed = calculator()->owed($f, 1);

    expect($owed->hours)->toBe(24.0)
        ->and($owed->notes)->toBe(['birthdate missing – counted as an adult']);
});

it('splits a mover between the lots', function () {
    $f = halfYear()->person(1)
        ->stay(1, 10, 'tenant', '2026-01-01', '2026-09-30')
        ->stay(1, 20, 'tenant', '2026-10-01')
        ->build();
    $calc = calculator();

    $onA = $calc->owed($f, 1, 10);

    expect($calc->owed($f, 1)->hours)->toBe(24.0)
        ->and($onA->hours)->toBe(12.0)
        ->and($onA->days)->toBe(92)
        ->and($onA->notes)->toBe(['part of the period (92 days)'])
        ->and($calc->owed($f, 1, 20)->hours)->toBe(12.0);
});

it('owes nothing for a house-sitter unless the rules say so', function () {
    $f = halfYear()->person(1)->stay(1, 10, 'house_sitter', '2026-07-01')->build();

    $owed = calculator()->owed($f, 1);

    expect($owed->hours)->toBe(0.0)
        ->and($owed->notes)->toBe(['staying temporarily (visitor or house-sitter) – no hours owed here'])
        ->and(calculator(['rolesOwing' => ['owner', 'tenant', 'family', 'other', 'house_sitter']])->owed($f, 1)->hours)->toBe(24.0);
});

it('takes off exempt days', function () {
    $full = halfYear()->person(1)->stay(1, 10, 'owner', '2020-01-01')
        ->exemption(1, '2026-03-03', null, 1.0, 'CC 3 Mar 2026')->build();
    $half = halfYear()->person(1)->stay(1, 10, 'owner', '2020-01-01')
        ->exemption(1, '2026-03-03', null, 0.5, 'CC 3 Mar 2026')->build();

    $owedFull = calculator()->owed($full, 1);
    $owedHalf = calculator()->owed($half, 1);

    expect($owedFull->hours)->toBe(0.0)
        ->and($owedFull->notes)->toBe(['exempt (CC 3 Mar 2026)'])
        ->and($owedHalf->hours)->toBe(12.0)
        ->and($owedHalf->notes)->toBe(['partly exempt (CC 3 Mar 2026)']);
});

it('counts an exemption only on the days the person owes', function () {
    $f = halfYear()->person(1)->stay(1, 10, 'owner', '2026-10-01')
        ->exemption(1, '2026-01-01', null, 0.5, 'CC 3 Mar 2026')->build();

    expect(calculator()->owed($f, 1)->hours)->toBe(6.0);
});

it('stops owing at the upper age', function () {
    $f = halfYear()->person(1, '1948-05-01')->stay(1, 10, 'owner', '2000-01-01')->build();

    $exempt = calculator(['exemptFromAge' => 75])->owed($f, 1);

    expect($exempt->hours)->toBe(0.0)
        ->and($exempt->notes)->toBe(['75 or over'])
        ->and(calculator()->owed($f, 1)->hours)->toBe(24.0);
});

it('owes up to the day before the upper age is reached inside the period', function () {
    $f = halfYear()->person(1, '1951-10-01')->stay(1, 10, 'owner', '2000-01-01')->build();

    $owed = calculator(['exemptFromAge' => 75])->owed($f, 1);

    expect($owed->days)->toBe(92)
        ->and($owed->hours)->toBe(12.0)
        ->and($owed->notes)->toBe(['turns 75 on 1 Oct 2026']);
});
