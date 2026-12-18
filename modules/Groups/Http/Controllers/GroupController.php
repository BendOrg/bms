<?php

namespace Modules\Groups\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Http\Requests\GroupRequest;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Roles\Roles;
use Modules\Groups\Tree\GroupTree;

/**
 * The community groups (the Coordination Committee, focus groups and teams) and their convenors (#186). Who belongs to a
 * group is ticked on each person's details; here a group is added, renamed or withdrawn, and a convenor role given
 * or ended (#367). Every change is audited; nothing is deleted.
 */
class GroupController extends Controller
{
    public function index(): View
    {
        $current = Group::current()->withCount('memberships')->get();
        $committee = $current->first(fn (Group $g) => $g->isCommittee());
        $focusGroups = $current->where('kind', 'focus_group')->sortBy('name')->values();

        // The tree in reading order: the committee, its own teams, then each focus group with its teams.
        $rows = collect();
        if ($committee !== null) {
            $rows->push($committee);
            $rows = $rows->concat($current->where('kind', 'team')->where('parent_id', $committee->id)->sortBy('name'));
            foreach ($focusGroups as $focusGroup) {
                $rows->push($focusGroup);
                $rows = $rows->concat($current->where('kind', 'team')->where('parent_id', $focusGroup->id)->sortBy('name'));
            }
        }
        // Anything the tree's rules do not place (older rows) still shows, after the tree.
        $rows = $rows->concat($current->whereNotIn('id', $rows->pluck('id'))->sortBy(fn (Group $g) => $g->name))->values();
        $rows->each(fn (Group $g) => $g->setRelation('parent', $current->firstWhere('id', $g->parent_id)));

        return view('groups::index', [
            'groups' => $rows,
            'committee' => $committee,
            'teamParents' => collect([$committee])->filter()->concat($focusGroups),
            'convenors' => GroupRole::currentOn(BendDate::today())->where('role', Role::Convenor->value)->with('contact')->orderBy('id')->get()->groupBy('group_id'),
        ]);
    }

    public function store(GroupRequest $request, GroupTree $tree): RedirectResponse
    {
        $data = $request->validated();
        $group = $tree->add($data['kind'], $data['name'], isset($data['parent_id']) ? (int) $data['parent_id'] : null);

        return redirect()->route('groups.show', $group->id)->with('status', "{$group->name} is added.");
    }

    public function show(int $communityGroup): View
    {
        $group = Group::current()->with('parent')->findOrFail($communityGroup);
        $today = BendDate::today();
        // The roles not ended, as stand-down finds them: one ended today no longer offers "No longer convenor".
        $roles = GroupRole::open()->where('group_id', $group->id)->orderBy('id')->get()->groupBy('contact_id');
        $memberships = GroupMembership::currentOn($today)->where('group_id', $group->id)->with('contact')->get()
            ->sortBy(fn (GroupMembership $m) => [$roles->has($m->contact_id) ? 0 : 1, $m->contact->name])->values();

        return view('groups::show', [
            'group' => $group,
            'memberships' => $memberships,
            'roles' => $roles,
            'convenorIds' => $roles->filter(fn ($held) => $held->contains('role', Role::Convenor))->keys()->all(),
            'convened' => Role::Convenor->fitsOn($group),
            'children' => $group->children()->orderBy('name')->get(),
            'newParents' => $group->kind === 'team'
                ? Group::current()->where(fn ($q) => $q->where('kind', 'committee')->orWhere('kind', 'focus_group'))->whereKeyNot($group->parent_id)->orderBy('kind')->orderBy('name')->get()
                : collect(),
            'people' => Contact::offerable()->people()->orderBy('first_name')->orderBy('last_name')->get(),
        ]);
    }

    public function rename(GroupRequest $request, GroupTree $tree, int $communityGroup): RedirectResponse
    {
        $group = $tree->rename(Group::current()->findOrFail($communityGroup), $request->validated('name'));

        return redirect()->route('groups.show', $group->id)->with('status', "The group is now called {$group->name}.");
    }

    public function move(GroupRequest $request, GroupTree $tree, int $communityGroup): RedirectResponse
    {
        $group = $tree->move(Group::current()->findOrFail($communityGroup), (int) $request->validated('parent_id'));

        return redirect()->route('groups.show', $group->id)->with('status', "{$group->name} now sits under {$group->parent?->name}.");
    }

    public function withdraw(GroupRequest $request, GroupTree $tree, int $communityGroup): RedirectResponse
    {
        $reason = $request->reason();
        $group = Group::current()->findOrFail($communityGroup);
        $tree->withdraw($group, $reason, $request->user());

        return redirect()->route('groups.index')->with('status', "{$group->name} is withdrawn.");
    }

    public function addConvenor(Request $request, Roles $roles, int $communityGroup): RedirectResponse
    {
        $group = Group::current()->findOrFail($communityGroup);
        $data = $request->validate(['contact_id' => ['required', 'integer']], ['contact_id.required' => 'Choose who convenes the group.']);
        $person = Contact::offerable()->people()->find((int) $data['contact_id'])
            ?? throw ValidationException::withMessages(['contact_id' => 'Choose a person from the list.']);

        $roles->give($person, $group, Role::Convenor, $request->user());

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->name} convenes {$group->name}.");
    }

    public function standDown(Request $request, Roles $roles, int $communityGroup, int $contact): RedirectResponse
    {
        $group = Group::current()->findOrFail($communityGroup);
        $person = Contact::query()->findOrFail($contact);
        $role = GroupRole::open()->where('group_id', $group->id)->where('contact_id', $person->id)->where('role', Role::Convenor->value)->first();
        abort_if($role === null, 404);

        $roles->end($role, $request->user());

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->name} no longer convenes {$group->name}, and stays a member.");
    }
}
