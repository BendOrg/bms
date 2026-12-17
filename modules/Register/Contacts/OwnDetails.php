<?php

namespace Modules\Register\Contacts;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;

/** Who may change their own details on My details (#341: read by the page and by the welcome step). */
final class OwnDetails
{
    /**
     * Whether the viewer may read their details but not change them: a log-in without edit-my-details. A
     * leaving user still confirms their own details, so is not read-only here.
     */
    public static function readOnly(Contact $viewer): bool
    {
        return ! $viewer->isLeavingUser() && Gate::forUser($viewer)->denies('edit-my-details');
    }
}
