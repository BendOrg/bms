<?php

namespace Modules\Groups\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Groups\Http\Requests\GroupRequest;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;

/** Adding people to a group, ending their membership and withdrawing one entered by mistake: the gate manage-members-of decides, group by group. */
class MemberController extends Controller
{
    public function store(Request $request, Memberships $memberships, int $communityGroup): RedirectResponse
    {
        $group = Group::current()->findOrFail($communityGroup);
        Gate::authorize('manage-members-of', $group);
        $data = $request->validate([
            'contact_id' => ['required', 'integer'],
            'from' => ['nullable', 'string', 'max:10'],
        ], ['contact_id.required' => 'Choose who joins the group.']);
        if ($group->isCommittee()) {
            // Its members are its role holders: giving a seat or a representative adds the membership (#387).
            throw ValidationException::withMessages(['contact_id' => 'The Coordination Committee is joined by holding a seat on it.']);
        }
        $person = Contact::offerable()->people()->find((int) $data['contact_id'])
            ?? throw ValidationException::withMessages(['contact_id' => 'Choose a person from the list.']);

        $memberships->add($person, $group, $request->user(), $data['from'] ?? null);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->getAttribute('name')} is now in {$group->label()}.");
    }

    public function end(Request $request, Memberships $memberships, GroupMembership $membership): RedirectResponse
    {
        $group = Group::current()->findOrFail($membership->group_id);
        Gate::authorize('manage-members-of', $group);
        $data = $request->validate(['until' => ['nullable', 'string', 'max:10']]);
        $person = Contact::query()->findOrFail($membership->contact_id);

        // Ending a role holder's membership ends their roles too: Memberships leaves it to whoever may end roles.
        $memberships->end($membership, $request->user(), $data['until'] ?? null);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->getAttribute('name')} is no longer in {$group->label()}.");
    }

    /** Withdraws a membership entered by mistake, with a reason; it then never counted. */
    public function withdraw(GroupRequest $request, Memberships $memberships, GroupMembership $membership): RedirectResponse
    {
        $group = Group::current()->findOrFail($membership->group_id);
        Gate::authorize('manage-members-of', $group);
        $reason = $request->reason();
        $person = Contact::query()->findOrFail($membership->contact_id);

        $memberships->withdraw($membership, $reason);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->getAttribute('name')}'s membership of {$group->label()} is withdrawn.");
    }
}
