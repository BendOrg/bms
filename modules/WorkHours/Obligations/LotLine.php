<?php

namespace Modules\WorkHours\Obligations;

use Modules\WorkHours\Obligations\Facts\LotFact;

/**
 * One lot of the period overview: who owed what, what was done, the shortfall and who is billed.
 */
final readonly class LotLine
{
    /** The "bill to" words for people to read (the payer's name, 'each person' and so on); code branches on $mode. */
    public string $billTo;

    /**
     * @param  BillMode  $mode  how the lot's line is billed
     * @param  ?string  $payerName  the payer's name when $mode is BillMode::Payer, otherwise null
     * @param  list<PersonLine>  $people
     * @param  list<Note>  $notes
     * @param  array<int, string>  $householdPayers  who receives each household's bills, by household id (0: the vacant-lot owner), when each household is billed
     * @param  ?string  $payerCurrency  the currency the billed owner pays in (Dollars, the alternative's name or 'not recorded'); null when residents are billed
     */
    public function __construct(
        public LotFact $lot,
        public LotKind $kind,
        public BillMode $mode,
        public ?string $payerName,
        public ?int $payerPersonId,
        public array $people,
        public float $owed,
        public float $done,
        public float $short,
        public float $amount,
        public float $passOn,
        public string $passOnTo,
        public array $notes,
        public array $householdPayers = [],
        public ?string $payerCurrency = null,
    ) {
        $this->billTo = ObligationWords::billTo($mode, $payerName);
    }
}
