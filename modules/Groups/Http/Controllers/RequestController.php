<?php

namespace Modules\Groups\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;

/** Whoever manages a group's members accepts or refuses a request to join it, from the group's page (#369). */
class RequestController extends Controller
{
    public function accept(Request $request, Memberships $memberships, GroupMembership $membership): RedirectResponse
    {
        $group = Group::current()->findOrFail($membership->group_id);
        Gate::authorize('manage-members-of', $group);
        $data = $request->validate(['from' => ['nullable', 'string', 'max:10']]);
        $person = Contact::query()->findOrFail($membership->contact_id);
        $memberships->accept($membership, $request->user(), $data['from'] ?? null);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->getAttribute('name')} is now in {$group->label()}.");
    }

    public function refuse(Request $request, Memberships $memberships, GroupMembership $membership): RedirectResponse
    {
        $group = Group::current()->findOrFail($membership->group_id);
        Gate::authorize('manage-members-of', $group);
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'Say why, so the person who asked can read it.']);
        $person = Contact::query()->findOrFail($membership->contact_id);
        $memberships->refuse($membership, $request->user(), $data['note']);

        return redirect()->route('groups.show', $group->id)->with('status', "The request from {$person->getAttribute('name')} is refused.");
    }
}
