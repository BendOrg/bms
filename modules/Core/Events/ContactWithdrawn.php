<?php

namespace Modules\Core\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Modules\Core\Models\Contact;

/**
 * A contact was withdrawn (Contact::withdraw), with the reason given. Dispatched inside the withdrawal's
 * transaction, after the audited save: a listener that throws undoes the withdrawal (see docs/current-state.md).
 */
final class ContactWithdrawn
{
    use Dispatchable;

    public function __construct(
        public readonly Contact $contact,
        public readonly string $reason,
    ) {}
}
