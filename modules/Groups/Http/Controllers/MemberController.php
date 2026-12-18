<?php

namespace Modules\Groups\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Members\Memberships;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;

/** Adding people to a group and ending their membership: the gate manage-members-of decides, group by group. */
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
        // Ending a membership ends the person's roles with it, so it is for whoever may end roles.
        $holdsRole = GroupRole::query()->where('contact_id', $membership->contact_id)->where('group_id', $group->id)
            ->where(fn ($q) => $q->currentOn(BendDate::today())->orWhere(fn ($open) => $open->open()))->exists();
        if ($holdsRole && Gate::denies('manage-group-roles')) {
            throw ValidationException::withMessages(['membership' => 'They hold a role in this group. Someone who manages roles must end it first.']);
        }

        $memberships->end($membership, $request->user(), $data['until'] ?? null);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->getAttribute('name')} is no longer in {$group->label()}.");
    }
}
