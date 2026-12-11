<?php

namespace Modules\WorkHours\Obligations;

use Modules\WorkHours\Obligations\Facts\LotFact;

/**
 * One lot of the period overview: who owed what, what was done, the shortfall and who is billed.
 */
final readonly class LotLine
{
    /**
     * @param  string  $kind  residents, vacant or organisation
     * @param  string  $billTo  the payer's name, 'each person' or 'not billed'
     * @param  list<PersonLine>  $people
     * @param  list<string>  $notes
     */
    public function __construct(
        public LotFact $lot,
        public string $kind,
        public string $billTo,
        public ?int $payerPersonId,
        public array $people,
        public float $owed,
        public float $done,
        public float $short,
        public float $amount,
        public float $passOn,
        public string $passOnTo,
        public array $notes,
        /** @var array<int, string> who receives each household's bills, by household id, when each household is billed */
        public array $householdPayers = [],
        /** The currency the billed owner pays in (Dollars, the alternative's name or 'not recorded'); null when residents are billed. */
        public ?string $payerCurrency = null,
    ) {}
}
