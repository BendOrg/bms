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
use Modules\Groups\Roles\Roles;

/**
 * Joining a group, leaving it, and saying since when one has been in it (#460). A person does so for themselves, or
 * a carer for someone they look after; nobody else has to agree.
 */
class JoinController extends Controller
{
    public function join(Request $request, Memberships $memberships, int $communityGroup): RedirectResponse
    {
        $person = $this->person($request);
        $group = Group::current()->findOrFail($communityGroup);
        $membership = $memberships->join($person, $group, $request->user());
        $who = $person->is($request->user()) ? "You're" : $person->getAttribute('name').' is';

        return back()->with('status', "{$who} now in {$group->label()}, since {$membership->from_date->format('j F Y')}. If that should be earlier, change the start day.");
    }

    public function leave(Request $request, Memberships $memberships, int $communityGroup): RedirectResponse
    {
        $person = $this->person($request);
        $group = Group::query()->findOrFail($communityGroup);
        $memberships->leave($person, $group, $request->user());

        return back()->with('status', "Left {$group->label()}.");
    }

    /** A convenor steps down by themselves and stays a member (#460). */
    public function stepDown(Request $request, Roles $roles, int $communityGroup): RedirectResponse
    {
        $person = $this->person($request);
        $group = Group::current()->findOrFail($communityGroup);
        $roles->stepDown($person, $group, $request->user());
        $who = $person->is($request->user()) ? 'You no longer convene' : $person->getAttribute('name').' no longer convenes';

        return back()->with('status', "{$who} {$group->label()}. The membership stays.");
    }

    /** The day a membership started: the member's own to say, or their carer's, or of whoever manages the group's members. */
    public function start(Request $request, Memberships $memberships, GroupMembership $membership): RedirectResponse
    {
        $user = $request->user();
        abort_if($user->isLeavingUser() || $user->withdrawn_at !== null, 403);
        $group = Group::current()->findOrFail($membership->group_id);
        $person = Contact::query()->findOrFail($membership->contact_id);
        abort_unless($person->is($user) || $user->isCarerOf($person) || Gate::allows('manage-members-of', $group), 403);
        $data = $request->validate(['from' => ['required', 'string', 'max:10']], ['from.required' => 'Give the day the membership started.']);

        $changed = $memberships->startOn($membership, $user, $data['from']);
        $who = $person->is($user) ? "You've" : $person->getAttribute('name').' has';

        return back()->with('status', "{$who} been in {$group->label()} since {$changed->from_date->format('j F Y')}.");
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
}
