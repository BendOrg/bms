<?php

namespace Modules\Core\Privacy;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;

/**
 * What the removal section of a contact's page shows: the open request, what stops it now, and what is
 * wiped at once and what waits (#76). The Register's contact page uses it.
 */
class RemovalPanel
{
    public function __construct(private readonly PersonalDataRegistry $registry) {}

    /**
     * Null when the viewer may not act on removals.
     *
     * @return array{request: ?RemovalRequest, blockers: mixed, waits: bool, canConfirm: bool}|null
     */
    public function for(Contact $person, Contact $viewer): ?array
    {
        if (! Gate::forUser($viewer)->allows('remove-personal-data')) {
            return null;
        }
        $request = RemovalRequest::query()->where('contact_id', $person->id)->whereIn('status', RemovalRequest::OPEN)->first();
        $everOnRoll = $this->registry->onRoll($person) || $this->registry->leftRollOn($person) !== null;

        return [
            'request' => $request,
            'blockers' => $this->registry->blockers($person),
            'waits' => $everOnRoll || $this->registry->hadBills($person),
            'canConfirm' => $request !== null && $request->status === RemovalRequest::PREPARED && (int) $request->prepared_by !== $viewer->id,
        ];
    }
}
