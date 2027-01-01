<?php

namespace Modules\Core\Pages;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\View\View;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\ViewingAs;
use Modules\Core\Console\BackupOverdue;
use Modules\Core\Console\NightlyWaiting;
use Modules\Core\Logins\LastSystemAdmin;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * What the site layout shows besides the page (#220): the menu, the name and log-in kind of whoever is
 * logged in, and the warnings an Admin page carries. The layout itself names no class and runs no query.
 */
class LayoutComposer
{
    public function __construct(private readonly Menu $menu, private readonly Request $request, private readonly ViewingAs $viewing) {}

    public function compose(View $view): void
    {
        $user = $this->request->user();
        if (! $user instanceof Contact) {
            $view->with(['menuEntries' => [], 'userName' => null, 'loginKindLabel' => null, 'viewingAs' => null, 'viewAsGroups' => [], 'onlyOneSystemAdmin' => false, 'backupOverdueHours' => null, 'nightlyWaiting' => []]);

            return;
        }
        $route = $this->request->route();
        $onAdminPage = $this->menu->isOnPageOf('admin', $this->request);
        $kind = $user->getAttribute('login');
        $viewed = $this->viewing->group($user);

        $view->with([
            'menuEntries' => $this->menu->entries($user, $route instanceof Route ? $route->getName() : null),
            'userName' => $user->getAttribute('name'),
            // "User" is the ordinary log-in and goes unsaid; the others show after the name.
            'loginKindLabel' => $kind instanceof LoginKind && $kind !== LoginKind::User && $viewed === null ? $kind->label() : null,
            // A system admin may view BMS as a group; while they do, every page says so and has the way back (#469).
            'viewingAs' => $viewed?->name,
            'viewAsGroups' => $user->isSystemAdmin() ? AccessGroup::query()->current()->orderBy('name')->pluck('name', 'key')->all() : [],
            // Every Admin page warns the system admins while they are only one, so that nobody is locked out.
            'onlyOneSystemAdmin' => $onAdminPage && $user->actsAsSystemAdmin() && LastSystemAdmin::count() === 1,
            // And everyone on an Admin page while the nightly backup is overdue (#236).
            'backupOverdueHours' => $onAdminPage && BackupOverdue::check() ? BackupOverdue::hours() : null,
            // And the nightly jobs that wait for the first version of their policy (#337).
            'nightlyWaiting' => $onAdminPage ? NightlyWaiting::all() : [],
        ]);
    }
}
