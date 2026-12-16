<?php

namespace Modules\Register\Pages;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * What the log-in panel on a contact's page (register::contacts._login, also answered alone to htmx) needs
 * besides $contact, worked out here rather than in the view (#220).
 */
class LoginPanelComposer
{
    public function __construct(private readonly Request $request) {}

    public function compose(View $view): void
    {
        $contact = $view->getData()['contact'];
        $viewer = $this->request->user();
        $isAdmin = $viewer instanceof Contact && $viewer->isSystemAdmin();
        $isSelf = $viewer instanceof Contact && $contact->is($viewer);
        // The groups to choose for a new log-in: only on the form a system admin sees for someone without one.
        $offersLogin = $isAdmin && ! $isSelf && ! $contact->isOrganisation() && ! $contact->hasLogin();

        $view->with([
            'isAdmin' => $isAdmin,
            'isSelf' => $isSelf,
            'canSeeGroups' => $viewer instanceof Contact && $viewer->can('view-access-groups'),
            'ordinaryLogin' => $contact->login === LoginKind::User,
            'accessGroupChoices' => $offersLogin ? AccessGroup::current()->orderBy('name')->get() : new Collection,
        ]);
    }
}
