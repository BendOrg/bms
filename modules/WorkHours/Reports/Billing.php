<?php

namespace Modules\WorkHours\Reports;

use Modules\WorkHours\Obligations\Charges;
use Modules\WorkHours\Obligations\LotLine;
use Modules\WorkHours\Obligations\ObligationWords;
use Modules\WorkHours\Obligations\PeriodOverview;
use Modules\WorkHours\Obligations\ShortfallLine;

/**
 * A period's bills as they are invoiced: the shortfall list's lines under whoever pays them, and what Bend
 * passes on under whoever gets it (#467). It adds up the figures of the overview and works out none of its own.
 */
final readonly class Billing
{
    /**
     * @param  list<PayerBill>  $payers  by name
     * @param  list<PassOnBill>  $passOns  by name
     */
    private function __construct(
        public array $payers,
        public array $passOns,
        public Charges $charges,
    ) {}

    /** @param  list<ShortfallLine>  $lines  the overview's shortfall lines */
    public static function of(PeriodOverview $overview, array $lines): self
    {
        $byPayer = [];
        foreach ($lines as $line) {
            // Two people can share a name, so the contact decides; a bill nobody is recorded for goes by its words.
            $byPayer[$line->payerContactId !== null ? 'id:'.$line->payerContactId : 'name:'.$line->payer][] = $line;
        }
        $payers = [];
        foreach ($byPayer as $theirs) {
            usort($theirs, fn (ShortfallLine $a, ShortfallLine $b): int => strnatcmp($a->lotNo, $b->lotNo));
            $payers[] = new PayerBill($theirs[0]->payer, $theirs);
        }
        usort($payers, fn (PayerBill $a, PayerBill $b): int => strnatcasecmp($a->payer, $b->payer));

        $byReceiver = [];
        foreach ($overview->lots as $lot) {
            if ($lot->passOn > 0) {
                $byReceiver[$lot->passOnTo][] = $lot;
            }
        }
        $passOns = [];
        foreach ($byReceiver as $to => $lots) {
            usort($lots, fn (LotLine $a, LotLine $b): int => strnatcmp($a->lot->lotNo, $b->lot->lotNo));
            $passOns[] = new PassOnBill((string) $to, $lots);
        }
        usort($passOns, fn (PassOnBill $a, PassOnBill $b): int => strnatcasecmp($a->to, $b->to));

        return new self($payers, $passOns, Charges::of($lines));
    }

    /** Whether an owner's bill is taken as dollars only because nobody recorded what they pay in. */
    public function lacksCurrency(): bool
    {
        return array_any($this->payers, fn (PayerBill $bill): bool => array_any($bill->lines, fn (ShortfallLine $l): bool => $l->currency === ObligationWords::currency(null, null)));
    }
}
