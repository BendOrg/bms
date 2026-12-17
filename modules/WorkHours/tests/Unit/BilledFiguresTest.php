<?php

use Illuminate\Database\Eloquent\Collection;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\PeriodBillLine;
use Modules\WorkHours\Obligations\BilledFigures;
use Modules\WorkHours\Obligations\ShortfallKind;
use Modules\WorkHours\Obligations\ShortfallLine;
use Modules\WorkHours\Obligations\ShortfallReason;

/** @param  list<array{?int, string, string, float, float}>  $rows  payer id, payer, lot, hours, amount */
function bfBill(array $rows): PeriodBill
{
    $bill = new PeriodBill;
    $bill->hours = array_sum(array_column($rows, 3));
    $bill->amount = array_sum(array_column($rows, 4));
    $bill->setRelation('lines', new Collection(array_map(function (array $row): PeriodBillLine {
        $line = new PeriodBillLine;
        [$line->payer_contact_id, $line->payer, $line->lot_no, $line->hours, $line->amount] = $row;
        $line->description = 'Work hours short';
        $line->currency = 'Dollars';

        return $line;
    }, $rows)));

    return $bill;
}

function bfLine(?int $payerId, string $payer, string $lot, float $hours, float $amount, string $currency = 'Dollars'): ShortfallLine
{
    return new ShortfallLine($payer, $lot, $hours, $amount, new ShortfallReason(ShortfallKind::HoursShort, 'Jul – Dec 2026'), $currency, $payerId);
}

it('sees no change when only a payer\'s name, the description or the order moved (#331)', function () {
    $bill = bfBill([[7, 'Olive Owner', '3', 20.0, 500.0], [8, 'Ozzie Owner', '4', 2.5, 62.5]]);

    $figures = BilledFigures::compare($bill, [
        bfLine(8, 'Ozzie Renamed', '4', 2.5, 62.5),
        bfLine(7, 'Removed person', '3', 20.0, 500.0, 'not recorded'),
    ]);

    expect($figures->changed())->toBeFalse();
});

it('sees a change in hours, an amount, a line added or gone, or another payer (#331)', function (array $live) {
    $bill = bfBill([[7, 'Olive Owner', '3', 20.0, 500.0]]);

    expect(BilledFigures::compare($bill, $live)->changed())->toBeTrue();
})->with([
    'hours' => [[bfLine(7, 'Olive Owner', '3', 19.0, 500.0)]],
    'amount' => [[bfLine(7, 'Olive Owner', '3', 20.0, 475.0)]],
    'added' => [[bfLine(7, 'Olive Owner', '3', 20.0, 500.0), bfLine(9, 'New', '5', 1.0, 25.0)]],
    'gone' => [[]],
    'another payer' => [[bfLine(9, 'Olive Owner', '3', 20.0, 500.0)]],
]);

it('narrows the check to some lots (#202)', function () {
    $bill = bfBill([[7, 'Olive Owner', '3', 20.0, 500.0], [8, 'Ozzie Owner', '4', 2.5, 62.5]]);
    $figures = BilledFigures::compare($bill, [bfLine(7, 'Olive Owner', '3', 20.0, 500.0), bfLine(8, 'Ozzie Owner', '4', 3.0, 75.0)]);

    expect($figures->changed(['3']))->toBeFalse()
        ->and($figures->changed(['4']))->toBeTrue()
        ->and($figures->changed())->toBeTrue()
        ->and($figures->liveHours)->toBe(23.0)
        ->and($figures->liveAmount)->toBe(575.0);
});

it('compares by name when the bill was made before recipients were stamped (#191)', function () {
    $bill = bfBill([[null, 'Olive Owner', '3', 20.0, 500.0]]);

    expect(BilledFigures::compare($bill, [bfLine(7, 'Olive Owner', '3', 20.0, 500.0)])->changed())->toBeFalse()
        ->and(BilledFigures::compare($bill, [bfLine(7, 'Olive Renamed', '3', 20.0, 500.0)])->changed())->toBeTrue();
});
