<?php

namespace Modules\Core\Privacy;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;

/**
 * What the removal section of a contact's page shows (the view core::removals._panel): the open request, what
 * stops it now, and what is wiped at once and what waits. The page that shows a contact includes the view with it.
 */
final class RemovalPanel
{
    /** @return array<string, mixed>|null null when the viewer may not act on removals */
    public static function for(Contact $person, Contact $viewer): ?array
    {
        if (! Gate::forUser($viewer)->allows('remove-personal-data')) {
            return null;
        }
        $registry = app(PersonalDataRegistry::class);
        $request = RemovalRequest::query()->where('contact_id', $person->id)->whereIn('status', RemovalRequest::OPEN)->first();
        $everOnRoll = $registry->onRoll($person) || $registry->leftRollOn($person) !== null;

        return [
            'request' => $request,
            'blockers' => $registry->blockers($person),
            'waits' => $everOnRoll || $registry->hadBills($person),
            'canConfirm' => $request !== null && $request->status === RemovalRequest::PREPARED && (int) $request->prepared_by !== $viewer->id,
        ];
    }
}
