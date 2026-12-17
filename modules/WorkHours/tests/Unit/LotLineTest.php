<?php

use Modules\WorkHours\Obligations\BillMode;
use Modules\WorkHours\Obligations\Facts\LotFact;
use Modules\WorkHours\Obligations\LotKind;
use Modules\WorkHours\Obligations\LotLine;
use Modules\WorkHours\Obligations\Note;

function llLine(LotKind $kind = LotKind::Residents, BillMode $mode = BillMode::Payer, float $amount = 10.0, ?string $currency = 'dollars'): LotLine
{
    return new LotLine(new LotFact(1, '7', 1), $kind, $mode, 'Olive', null, [], 5, 3, 2, $amount, 0, '', [], payerCurrency: $currency);
}

// What the overview page shows for a lot, worked out on the line, not in the view (#220).
it('names who lives on a lot with nobody listed', function () {
    expect(llLine(LotKind::Organisation)->nobodyLabel())->toBe('Owned by an organisation')
        ->and(llLine(LotKind::Vacant)->nobodyLabel())->toBe('Nobody')
        ->and(llLine()->nobodyLabel())->toBe('Nobody');
});

it('shows the payer\'s currency only for one payer with an amount to bill', function () {
    expect(llLine()->showsPayerCurrency())->toBeTrue()
        ->and(llLine(mode: BillMode::EachPerson)->showsPayerCurrency())->toBeTrue()
        ->and(llLine(mode: BillMode::EachHousehold)->showsPayerCurrency())->toBeFalse()
        ->and(llLine(amount: 0)->showsPayerCurrency())->toBeFalse()
        ->and(llLine(currency: null)->showsPayerCurrency())->toBeFalse();
});

it('gives a note its words', function () {
    expect(Note::owedOnAnotherLot()->words())->toBe('also owed hours in another lot this period');
});
