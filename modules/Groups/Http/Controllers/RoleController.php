<?php

namespace Modules\Groups\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Groups\Http\Requests\GroupRequest;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;

/** Giving, ending and withdrawing roles, the convenor's included: whoever holds manage-group-roles (the route checks). */
class RoleController extends Controller
{
    public function store(Request $request, Roles $roles, int $communityGroup): RedirectResponse
    {
        $group = Group::current()->findOrFail($communityGroup);
        Gate::authorize('manage-group-roles');
        $data = $request->validate([
            'contact_id' => ['required', 'integer'],
            'role' => ['required', Rule::in(array_map(fn (Role $r) => $r->value, Role::cases()))],
            'from' => ['nullable', 'string', 'max:10'],
            'represents_group_id' => ['nullable', 'integer'],
            'represents_contact_id' => ['nullable', 'integer'],
        ], [
            'contact_id.required' => 'Choose who holds the role.',
            'role.required' => 'Choose the role.',
            'role.in' => 'Choose a role from the list.',
        ]);

        $person = Contact::offerable()->people()->find((int) $data['contact_id'])
            ?? throw ValidationException::withMessages(['contact_id' => 'Choose a person from the list.']);
        $role = Role::from($data['role']);
        $representsGroup = null;
        $representsOrganisation = null;
        if (! empty($data['represents_group_id'])) {
            $representsGroup = Group::current()->find((int) $data['represents_group_id'])
                ?? throw ValidationException::withMessages(['represents' => 'Choose a group from the list.']);
        }
        if (! empty($data['represents_contact_id'])) {
            $representsOrganisation = Contact::offerable()->whereNotNull('organisation_name')->where('organisation_name', '<>', '')->find((int) $data['represents_contact_id'])
                ?? throw ValidationException::withMessages(['represents' => 'Choose an organisation from the list.']);
        }

        $roles->give($person, $group, $role, $request->user(), $data['from'] ?? null, $representsGroup, $representsOrganisation);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->getAttribute('name')} is now {$this->name($role)} of {$group->label()}".($representsGroup === null ? '' : ", and a member of {$representsGroup->label()}").'.');
    }

    public function end(Request $request, Roles $roles, GroupRole $role): RedirectResponse
    {
        Gate::authorize('manage-group-roles');
        $data = $request->validate(['until' => ['nullable', 'string', 'max:10']]);
        $group = Group::current()->findOrFail($role->group_id);
        $person = Contact::query()->findOrFail($role->contact_id);

        $roles->end($role, $request->user(), $data['until'] ?? null);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->getAttribute('name')} no longer holds the role of {$this->name($role->role)}, and stays a member.");
    }

    /** Withdraws a role given by mistake, with a reason; it then never counted. The membership stays. */
    public function withdraw(GroupRequest $request, Roles $roles, GroupRole $role): RedirectResponse
    {
        Gate::authorize('manage-group-roles');
        $reason = $request->reason();
        $group = Group::current()->findOrFail($role->group_id);
        $person = Contact::query()->findOrFail($role->contact_id);

        $roles->withdraw($role, $reason);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->getAttribute('name')}'s role of {$this->name($role->role)} is withdrawn.");
    }

    private function name(Role $role): string
    {
        return strtolower($role->label());
    }
}
