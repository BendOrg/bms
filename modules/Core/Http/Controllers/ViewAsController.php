<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\ViewingAs;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * A system admin views BMS as an access group, and switches back (#469). Both ask what the log-in is, not what
 * it may do now: otherwise nobody could switch back, or from one group to another.
 */
class ViewAsController extends Controller
{
    public function __construct(private readonly ViewingAs $viewing) {}

    public function start(Request $request): RedirectResponse
    {
        $user = $this->systemAdmin($request);
        $data = $request->validate(['access_group' => ['required', 'string']], ['access_group.required' => 'Choose a group.']);
        $group = AccessGroup::query()->current()->where('key', $data['access_group'])->first()
            ?? throw ValidationException::withMessages(['access_group' => 'Choose a group from the list.']);

        $this->viewing->start($group);
        AuditTrail::record('core', 'view_as_start', "{$user->auditRef()} began viewing BMS as the access group {$group->name}.", $group);

        return redirect()->route('home');
    }

    public function stop(Request $request): RedirectResponse
    {
        $user = $this->systemAdmin($request);
        $group = $this->viewing->group($user);
        $this->viewing->stop();
        if ($group !== null) {
            AuditTrail::record('core', 'view_as_stop', "{$user->auditRef()} stopped viewing BMS as the access group {$group->name}.", $group);
        }

        // The page they were on, now with a system admin's rights.
        return redirect()->back(fallback: route('home'));
    }

    private function systemAdmin(Request $request): Contact
    {
        $user = $request->user();
        abort_unless($user instanceof Contact && $user->isSystemAdmin(), 403, 'Only a system admin can view BMS as an access group.');

        return $user;
    }
}
