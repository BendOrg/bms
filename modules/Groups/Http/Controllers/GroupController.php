<?php

namespace Modules\Groups\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Groups\Http\Requests\GroupRequest;
use Modules\Groups\Members\GroupMemberships;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Tree\GroupTree;

/**
 * The community groups (the Coordination Committee, focus groups and teams) and their convenors (#186). Who belongs to a
 * group is ticked on each person's details; here a group is added, renamed or withdrawn, and a convenor role given
 * or ended (#367). Every change is audited; nothing is deleted.
 */
class GroupController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $current = Group::current()->get();
        $committee = $current->first(fn (Group $g) => $g->isCommittee());
        $focusGroups = $current->where('kind', 'focus_group')->sortBy('name')->values();

        // The tree in reading order, one card each: the committee with its own teams, then each focus group with its teams (#417).
        $holders = $this->holders();
        $cards = [];
        if ($committee !== null) {
            foreach ([$committee, ...$focusGroups] as $head) {
                $teams = $current->where('kind', 'team')->where('parent_id', $head->id)->sortBy('name')->values();
                $cards[] = ['head' => $head, 'teams' => $teams, 'teamsWithoutConvenor' => $teams->filter(fn (Group $team) => ! $holders->has($team->id))->count()];
            }
        }
        $placed = collect($cards)->flatMap(fn (array $card) => [$card['head']->id, ...$card['teams']->pluck('id')]);
        // Anything the tree's rules do not place (older rows) still shows, after the cards.
        $others = $current->whereNotIn('id', $placed)->sortBy(fn (Group $g) => $g->name)->values();
        $current->each(fn (Group $g) => $g->setRelation('parent', $current->firstWhere('id', $g->parent_id)));

        return view('groups::index', [
            'hasGroups' => $current->isNotEmpty(),
            'cards' => $cards,
            'others' => $others,
            'committee' => $committee,
            'teamParents' => collect([$committee])->filter()->concat($focusGroups),
            'holders' => $holders,
            'counts' => $this->counts(),
            'canManage' => Gate::allows('manage-groups'),
            'join' => $this->join($user),
        ]);
    }

    /**
     * Roles held today, the last day included, as the gates read them, by group.
     *
     * @return Collection<int, Collection<int, GroupRole>>
     */
    private function holders(): Collection
    {
        return GroupRole::currentOn(BendDate::today())->whereIn('role', [Role::Convenor->value, Role::Representative->value])
            ->with(['contact', 'representsGroup.parent', 'representsContact'])->orderBy('id')->get()->toBase()->groupBy('group_id');
    }

    /** @return Collection<int, int>|null how many members each group has, for someone who may see them */
    private function counts(): ?Collection
    {
        return Gate::allows('view-group-members')
            ? GroupMembership::currentOn(BendDate::today())->selectRaw('group_id, count(*) as total')->groupBy('group_id')->pluck('total', 'group_id')
            : null;
    }

    /**
     * Joining moved here from My details (#417): the same buttons, for the user only. A leaving user and the
     * read-only auditor ask for nothing.
     *
     * @return array{memberOf: list<int>, waiting: array<int, int>}|null
     */
    private function join(?Contact $user): ?array
    {
        return $user !== null && Gate::allows('edit-my-details') && ! $user->isLeavingUser() && $user->withdrawn_at === null
            ? ['memberOf' => GroupMemberships::groupIds($user), 'waiting' => GroupMemberships::waiting($user)]
            : null;
    }

    public function store(GroupRequest $request, GroupTree $tree): RedirectResponse
    {
        $data = $request->validated();
        $group = $tree->add($data['kind'], $data['name'], isset($data['parent_id']) ? (int) $data['parent_id'] : null);

        return redirect()->route('groups.show', $group->id)->with('status', "{$group->name} is added.");
    }

    public function show(Request $request, Groups $groups, int $communityGroup): View
    {
        $group = Group::current()->with('parent')->findOrFail($communityGroup);
        $children = $group->children()->orderBy('name')->get();
        $teams = $children->where('kind', 'team')->values();
        $today = BendDate::today();
        $held = GroupRole::currentOn($today)->where('group_id', $group->id)->with(['contact', 'representsGroup.parent', 'representsContact'])->orderBy('id')->get();
        $canSeeMembers = Gate::allows('see-members-of', $group);
        $canManageRoles = Gate::allows('manage-group-roles');
        $canManageMembers = Gate::allows('manage-members-of', $group);

        $memberships = $canSeeMembers
            ? GroupMembership::currentOn($today)->where('group_id', $group->id)->with('contact')->get()->sortBy(fn (GroupMembership $m) => (string) $m->contact->getAttribute('name'))->values()
            : collect();
        // Names only, from Core's contacts: Groups sits below Register and offers no contact details (#368).
        $picker = $canManageRoles || $canManageMembers;

        return view('groups::show', [
            'group' => $group,
            'held' => $held,
            'seats' => $group->isCommittee() ? collect(Role::OFFICER_SEATS)->map(fn (Role $seat) => ['label' => $seat->label(), 'holders' => $held->where('role', $seat)->values()]) : collect(),
            'others' => $group->isCommittee() ? $held->where('role', Role::Representative)->values() : $held->where('role', Role::Convenor)->values(),
            'memberships' => $memberships,
            'requests' => $canManageMembers
                ? GroupMembership::open()->where('state', MembershipState::Requested->value)->where('group_id', $group->id)->with('contact')->orderBy('id')->get()
                : collect(),
            // Someone else answers one's own request to join, except a system admin's (#452).
            'viewerId' => $request->user()->id,
            'acceptsOwn' => $request->user()->isSystemAdmin(),
            'canSeeMembers' => $canSeeMembers,
            'canManageMembers' => $canManageMembers,
            'canManageRoles' => $canManageRoles,
            'canManageGroups' => Gate::allows('manage-groups'),
            'roleChoices' => collect(Role::cases())->filter(fn (Role $role) => $role->fitsOn($group))->values(),
            'children' => $children,
            // The teams as the groups list shows them; a team has none of its own.
            'teams' => $teams,
            'holders' => $teams->isEmpty() ? collect() : $this->holders(),
            'counts' => $teams->isEmpty() ? null : $this->counts(),
            'join' => $teams->isEmpty() ? null : $this->join($request->user()),
            'newParents' => $group->kind === 'team'
                ? Group::current()->where(fn ($q) => $q->where('kind', 'committee')->orWhere('kind', 'focus_group'))->whereKeyNot($group->parent_id)->orderBy('kind')->orderBy('name')->get()
                : collect(),
            'people' => $picker ? Contact::offerable()->people()->orderBy('first_name')->orderBy('last_name')->get() : collect(),
            'organisations' => $canManageRoles && $group->isCommittee()
                ? Contact::offerable()->whereNotNull('organisation_name')->where('organisation_name', '<>', '')->orderBy('organisation_name')->get()
                : collect(),
            'representable' => $canManageRoles && $group->isCommittee()
                ? $groups->current()->reject(fn (Group $g) => $g->isCommittee())->values()
                : collect(),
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
}
