<?php

namespace Modules\Register\Pages;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Modules\Core\Access\LoginKind;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Logins\LoginEmailChange;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * What the log-in panel on a contact's page (register::contacts._login, also answered alone to htmx) needs
 * besides $contact, worked out here rather than in the view (#220).
 */
class LoginPanelComposer
{
    public function __construct(private readonly Request $request, private readonly LoginEmailChange $emailChange) {}

    public function compose(View $view): void
    {
        $contact = $view->getData()['contact'];
        $viewer = $this->request->user();
        $isAdmin = $viewer instanceof Contact && $viewer->actsAsSystemAdmin();
        $isSelf = $viewer instanceof Contact && $contact->is($viewer);
        // The groups to choose for a new log-in: only on the form a system admin sees for someone without one.
        $offersLogin = $isAdmin && ! $isSelf && ! $contact->isOrganisation() && ! $contact->hasLogin();

        $view->with([
            'isAdmin' => $isAdmin,
            'isSelf' => $isSelf,
            'canSeeGroups' => $viewer instanceof Contact && $viewer->can('view-access-groups'),
            'ordinaryLogin' => $contact->login === LoginKind::User,
            // A system admin's request to move the log-in email, waiting for the person to confirm it (#316).
            'waitingEmail' => $isAdmin && ! $isSelf && $contact->hasLogin() ? $this->emailChange->waitingAdminRequest($contact) : null,
            // The address they last confirmed, when it is not their email now: a log-in there needs a reason (#344).
            'confirmedElsewhere' => $offersLogin && InviteUser::notAtConfirmedEmail($contact) !== null ? (string) $contact->confirmed_email : null,
            'accessGroupChoices' => $offersLogin ? AccessGroup::current()->orderBy('name')->get() : new Collection,
        ]);
    }
}
