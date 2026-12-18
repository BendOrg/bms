<?php

namespace Modules\Groups\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\Core\Models\Contact;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;

/**
 * Asking to join a group, taking the request back, and leaving, from My details (#369). The person asks for
 * themselves, or a carer for someone they look after. Answering a request is RequestController's.
 */
class JoinController extends Controller
{
    public function join(Request $request, Memberships $memberships, int $communityGroup): RedirectResponse
    {
        $person = $this->person($request);
        $group = Group::current()->findOrFail($communityGroup);
        $memberships->ask($person, $group);

        return back()->with('status', "Asked to join {$group->label()}. A convenor will answer.");
    }

    public function cancel(Request $request, Memberships $memberships, GroupMembership $membership): RedirectResponse
    {
        $this->personOf($request, $membership);
        $group = Group::query()->findOrFail($membership->group_id);
        $memberships->cancel($membership, $request->user());

        return back()->with('status', "The request to join {$group->label()} is cancelled.");
    }

    public function leave(Request $request, Memberships $memberships, int $communityGroup): RedirectResponse
    {
        $person = $this->person($request);
        $group = Group::query()->findOrFail($communityGroup);
        $memberships->leave($person, $group);

        return back()->with('status', "Left {$group->label()}.");
    }

    /** Whom the button is for: the user, or someone they look after (`person`). A leaving user and the read-only auditor change nothing. */
    private function person(Request $request): Contact
    {
        $user = $request->user();
        abort_if($user->isLeavingUser() || $user->withdrawn_at !== null, 403);
        $asked = $request->input('person');
        if ($asked === null || $asked === '' || (int) $asked === $user->id) {
            return $user;
        }
        $person = Contact::current()->findOrFail((int) $asked);
        abort_unless($user->isCarerOf($person), 403);

        return $person;
    }

    private function personOf(Request $request, GroupMembership $membership): Contact
    {
        $user = $request->user();
        abort_if($user->isLeavingUser() || $user->withdrawn_at !== null, 403);
        $person = Contact::query()->findOrFail($membership->contact_id);
        abort_unless($person->id === $user->id || $user->isCarerOf($person), 403);

        return $person;
    }
}
