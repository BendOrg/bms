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
     * @param  ?int  $payerContactId  the contact billed when $mode is BillMode::Payer, an organisation included; otherwise null (#191)
     * @param  array<int, ?int>  $householdPayerIds  the contacts of $householdPayers, by household id (#191)
     * @param  bool  $pooled  an organisation's lot whose short is its share of the organisation's pooled shortfall (#411)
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
        public ?int $payerContactId = null,
        public array $householdPayerIds = [],
        public bool $pooled = false,
    ) {
        $this->billTo = ObligationWords::billTo($mode, $payerName);
    }

    /** What the people column says when nobody on the lot owes hours. */
    public function nobodyLabel(): string
    {
        return $this->kind === LotKind::Organisation ? 'Owned by an organisation' : 'Nobody';
    }

    /** Whether the line names the currency its one payer pays in: each household's own shows on the shortfall list. */
    public function showsPayerCurrency(): bool
    {
        return $this->payerCurrency !== null && $this->amount > 0 && $this->mode !== BillMode::EachHousehold;
    }
}
