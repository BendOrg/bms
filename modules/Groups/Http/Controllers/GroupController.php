<?php

namespace Modules\Groups\Http\Controllers;

use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;

/**
 * The community groups (focus groups, teams and committees) and their convenors (#186). Who belongs to a
 * group is ticked on each person's details; here a group is added, renamed or withdrawn, and its convenors
 * named or stood down. Every change is audited; nothing is deleted.
 */
class GroupController extends Controller
{
    private const NAME_TAKEN = 'Another current group there already has that name.';

    public function index(): View
    {
        return view('groups::index', [
            'groups' => Group::current()->with('parent')->withCount('memberships')->get()->sortBy(fn (Group $g) => $g->label())->values(),
            'parents' => Group::current()->whereNull('parent_id')->orderBy('name')->get(),
            'convenors' => GroupMembership::current()->where('group_role', 'convenor')->with('contact')->get()->groupBy('group_id'),
            'kinds' => Group::KINDS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'kind' => ['required', Rule::in(array_keys(Group::KINDS))],
            'parent_id' => ['nullable', 'integer'],
        ], [
            'name.required' => 'Give the group a name.',
            'kind.required' => 'Say whether it is a focus group, a team or a committee.',
            'kind.in' => 'Say whether it is a focus group, a team or a committee.',
        ]);

        $group = $this->keepingNamesUnique(fn () => DB::transaction(function () use ($data) {
            $parentId = isset($data['parent_id']) ? (int) $data['parent_id'] : null;
            if ($parentId !== null && ! Group::current()->whereNull('parent_id')->whereKey($parentId)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['parent_id' => 'Choose a current group from the list, or none.']);
            }
            $name = $this->uniqueName($data['name'], $parentId, null);

            $group = new Group;
            $group->kind = $data['kind'];
            $group->name = $name;
            $group->parent_id = $parentId;
            $group->save();

            return $group;
        }, 3));

        return redirect()->route('groups.show', $group->id)->with('status', "{$group->name} is added.");
    }

    public function show(int $communityGroup): View
    {
        $group = Group::current()->with('parent')->findOrFail($communityGroup);
        $memberships = GroupMembership::current()->where('group_id', $group->id)->with('contact')->get()
            ->sortBy(fn (GroupMembership $m) => [$m->group_role === 'convenor' ? 0 : 1, $m->contact->name])->values();

        return view('groups::show', [
            'group' => $group,
            'memberships' => $memberships,
            'children' => $group->children()->orderBy('name')->get(),
            'people' => Contact::offerable()->people()->orderBy('first_name')->orderBy('last_name')->get(),
        ]);
    }

    public function rename(Request $request, int $communityGroup): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150']], ['name.required' => 'Give the group a name.']);

        $group = $this->keepingNamesUnique(fn () => DB::transaction(function () use ($communityGroup, $data) {
            $group = Group::current()->lockForUpdate()->findOrFail($communityGroup);
            // An instance save, so the audit entry keeps the old and the new name.
            $group->name = $this->uniqueName($data['name'], $group->parent_id, $group->id);
            $group->save();

            return $group;
        }, 3));

        return redirect()->route('groups.show', $group->id)->with('status', "The group is now called {$group->name}.");
    }

    public function withdraw(Request $request, int $communityGroup): RedirectResponse
    {
        $reason = $this->withdrawalReason($request);
        $group = Group::current()->findOrFail($communityGroup);
        $group->withdrawWithMembers($reason);

        return redirect()->route('groups.index')->with('status', "{$group->name} is withdrawn.");
    }

    public function addConvenor(Request $request, int $communityGroup): RedirectResponse
    {
        $group = Group::current()->findOrFail($communityGroup);
        $data = $request->validate(['contact_id' => ['required', 'integer']], ['contact_id.required' => 'Choose who convenes the group.']);
        $person = Contact::offerable()->people()->find((int) $data['contact_id'])
            ?? throw ValidationException::withMessages(['contact_id' => 'Choose a person from the list.']);

        $group->makeConvenor($person);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->name} convenes {$group->name}.");
    }

    public function standDown(int $communityGroup, int $contact): RedirectResponse
    {
        $group = Group::current()->findOrFail($communityGroup);
        $person = Contact::query()->findOrFail($contact);
        abort_unless(GroupMembership::current()->where('group_id', $group->id)->where('contact_id', $person->id)->where('group_role', 'convenor')->exists(), 404);

        $group->standDownConvenor($person);

        return redirect()->route('groups.show', $group->id)->with('status', "{$person->name} no longer convenes {$group->name}, and stays a member.");
    }

    /**
     * Runs the save. Two requests at once can both pass uniqueName(), as a top-level group has no parent
     * row to lock; the unique key on the groups table then refuses the second, with the same message (#193).
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T
     */
    private function keepingNamesUnique(Closure $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => self::NAME_TAKEN]);
        }
    }

    /**
     * The reason for withdrawing, trimmed: required, not blank, at most 200 characters, as the register asks
     * it of every withdrawal (#189). Groups sits below the register, so it states the rule here.
     */
    private function withdrawalReason(Request $request): string
    {
        $message = 'Give a reason for withdrawing it.';
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => $message]);
        $reason = trim((string) $data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => $message]);
        }

        return $reason;
    }

    /** The trimmed name, refused when another current group beside it already has it. */
    private function uniqueName(string $name, ?int $parentId, ?int $ignore): string
    {
        $name = trim($name);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the group a name.']);
        }
        $taken = Group::current()->where('name', $name)
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
            ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => self::NAME_TAKEN]);
        }

        return $name;
    }
}
