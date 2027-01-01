<?php

namespace Modules\WorkHours\Obligations;

use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\PeriodBillLine;

/**
 * A billed period's lines beside its live shortfall lines, for the "figures have changed since billing"
 * notice (#202). Only figures count: each line's payer (by contact id), lot, hours and amount. A payer
 * renamed, a person's data removed, a description or currency reworded, or the lines in another order
 * is no change (#331).
 *
 * A bill made before recipients were stamped (#191) has no payer ids, so its lines are matched by the
 * payer's name instead.
 */
final readonly class BilledFigures
{
    /**
     * @param  list<array{string, string, int, int}>  $billed  payer, lot, hundredths, cents
     * @param  list<array{string, string, int, int}>  $live
     */
    private function __construct(
        public PeriodBill $bill,
        private array $billed,
        private array $live,
        public float $liveHours,
        public float $liveAmount,
        /** The totals by currency, as billed and now (#467). */
        public Charges $billedCharges,
        public Charges $liveCharges,
    ) {}

    /** @param  list<ShortfallLine>  $lines  the period's live shortfall lines */
    public static function compare(PeriodBill $bill, array $lines): self
    {
        /** @var Collection<int, PeriodBillLine> $billedLines */
        $billedLines = $bill->lines;
        $byName = $billedLines->contains(fn (PeriodBillLine $l): bool => $l->payer_contact_id === null);

        $billed = $billedLines->map(fn (PeriodBillLine $l): array => [
            $byName ? 'name:'.$l->payer : 'id:'.$l->payer_contact_id,
            $l->lot_no,
            Hours::fromFloat($l->hours)->hundredths,
            Money::fromFloat($l->amount)->cents,
        ])->values()->all();
        $live = array_map(fn (ShortfallLine $l): array => [
            $byName || $l->payerContactId === null ? 'name:'.$l->payer : 'id:'.$l->payerContactId,
            $l->lotNo,
            Hours::fromFloat($l->hours)->hundredths,
            Money::fromFloat($l->amount)->cents,
        ], $lines);

        return new self(
            $bill,
            $billed,
            $live,
            Hours::sum(array_map(fn (ShortfallLine $l): Hours => Hours::fromFloat($l->hours), $lines))->toFloat(),
            Money::sum(array_map(fn (ShortfallLine $l): Money => Money::fromFloat($l->amount), $lines))->toFloat(),
            Charges::of($billedLines),
            Charges::of($lines),
        );
    }

    /**
     * Whether the figures differ from those billed, on the given lots only when lot numbers are given.
     *
     * @param  ?list<string>  $lotNos
     */
    public function changed(?array $lotNos = null): bool
    {
        return self::sorted($this->billed, $lotNos) !== self::sorted($this->live, $lotNos);
    }

    /**
     * @param  list<array{string, string, int, int}>  $rows
     * @param  ?list<string>  $lotNos
     * @return list<string>
     */
    private static function sorted(array $rows, ?array $lotNos): array
    {
        $keys = [];
        foreach ($rows as $row) {
            if ($lotNos === null || in_array($row[1], $lotNos, true)) {
                $keys[] = implode("\x1f", $row);
            }
        }
        sort($keys);

        return $keys;
    }
}
