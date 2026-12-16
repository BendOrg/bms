<?php

use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodFacts;
use Modules\WorkHours\Obligations\ShortfallLine;
use Modules\WorkHours\tests\Unit\FactsBuilder;

/**
 * Each shortfall line names the contact who receives the bill, so the bill made from it keeps the
 * recipient of that moment, not whoever holds the tick later (#191).
 *
 * @param  array<string, mixed>  $overrides
 * @return list<array{string, ?int}>
 */
function brRecipients(PeriodFacts $f, array $overrides = []): array
{
    $calc = new ObligationCalculator(FactsBuilder::rules(array_merge(['ratePerHour' => 25.0], $overrides)));

    return array_map(fn (ShortfallLine $l) => [$l->payer, $l->payerContactId], $calc->shortfall($calc->overview($f)));
}

it('names the owner who receives the invoice on the lot\'s line (#191)', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(5)->person(6)
        ->stay(1, 10, 'tenant', '2020-01-01')
        ->owner(10, 5, '2015-01-01', receivesInvoice: false)->owner(10, 6, '2016-01-01', receivesInvoice: true)
        ->done(1, 20)->build();

    expect(brRecipients($f))->toBe([['Person 6', 6]]);
});

it('names an organisation owner billed for the shortfall (#191)', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(7)
        ->stay(1, 10, 'tenant', '2020-01-01')
        ->owner(10, 7, '2015-01-01', organisation: true)
        ->done(1, 20)->build();

    expect(brRecipients($f, ['orgBilling' => 'shortfall', 'orgRate' => 25.0]))->toBe([['Organisation 7', 7]]);
});

it('names each person when each person is billed (#191)', function () {
    $f = FactsBuilder::halfYear()->person(1, 'Ada Lane')->person(2, 'Bo Reed')
        ->stay(1, 10, 'owner', '2020-01-01')->stay(2, 10, 'owner', '2020-01-01')
        ->owner(10, 1, '2020-01-01')->done(1, 20)->build();

    expect(brRecipients($f, ['billTo' => 'person']))->toBe([['Ada Lane', 1], ['Bo Reed', 2]]);
});

it('names the ticked resident of each household, else its first resident (#191)', function () {
    $f = FactsBuilder::halfYear()->person(1, 'Ada Lane')->person(2, 'Bo Reed')->person(3, 'Cy Moss')->person(4, 'Di Fox')
        ->stay(1, 10, 'tenant', '2020-01-01', householdId: 101)
        ->stay(2, 10, 'family', '2020-01-01', householdId: 101, receivesBills: true)
        ->stay(4, 10, 'tenant', '2021-01-01', householdId: 102)
        ->stay(3, 10, 'tenant', '2020-01-01', householdId: 102)
        ->owner(10, 9, '2015-01-01')->build();

    expect(brRecipients($f, ['billTo' => 'household']))->toBe([['Bo Reed', 2], ['Cy Moss', 3]]);
});

it('names the owner on a vacant lot\'s household line, and a seller billed apart (#191)', function () {
    $f = FactsBuilder::halfYear()->person(5)->person(6)
        ->lot(10)->owner(10, 5, '2015-01-01', '2026-09-30')->owner(10, 6, '2026-10-01')
        ->build();

    expect(brRecipients($f, ['billTo' => 'household']))->toEqualCanonicalizing([['Person 5', 5], ['Person 6', 6]])
        ->and(brRecipients($f))->toEqualCanonicalizing([['Person 5', 5], ['Person 6', 6]]);
});

it('names nobody when the lot has no owner to bill (#191)', function () {
    $f = FactsBuilder::halfYear()->person(1)->stay(1, 10, 'tenant', '2020-01-01')->build();

    expect(brRecipients($f))->toBe([['no owner recorded', null]]);
});

it('bills a current owner, not one whose ownership ended with a stale invoice tick (#191)', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(5)->person(6)
        ->stay(1, 10, 'tenant', '2020-01-01')
        ->owner(10, 5, '2010-01-01', '2026-09-30', receivesInvoice: true)->owner(10, 6, '2015-01-01', receivesInvoice: false)
        ->done(1, 20)->build();

    expect(brRecipients($f))->toBe([['Person 6', 6]]);
});
