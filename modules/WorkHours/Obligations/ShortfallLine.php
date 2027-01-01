<?php

namespace Modules\WorkHours\Obligations;

/**
 * One line of the shortfall list the Treasurer checks before invoicing.
 */
final readonly class ShortfallLine
{
    /** The invoice description, written from $reason by ObligationWords. */
    public string $description;

    public function __construct(
        public string $payer,
        public string $lotNo,
        public float $hours,
        public float $amount,
        public ShortfallReason $reason,
        /** The currency the bill is paid in: Dollars, the alternative's name, 'not recorded', or '' when a resident is billed. */
        public string $currency = '',
        /** The contact who receives the bill, kept on the bill when it is made (#191); null when nobody is recorded. */
        public ?int $payerContactId = null,
    ) {
        $this->description = ObligationWords::shortfall($reason);
    }

    /** The amount as it is written, with * for the alternative currency (#467). */
    public function charge(): string
    {
        return Charges::amount($this->amount, $this->currency);
    }
}
