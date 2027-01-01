<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\LoginKind;
use Modules\Core\Logins\WorkingLogin;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Pages\PersonPages;
use Modules\Core\TwoStep\TwoStepRule;

/**
 * Admin ▾ Access groups: the list, and a group's page with its abilities by module and its members.
 * Whoever holds view-access-groups reads them; only a system admin creates, renames and withdraws a group
 * and ticks or unticks its abilities. Members are added and removed in AccessGroupMemberController.
 */
class AccessGroupController extends Controller
{
    public function __construct(
        private readonly AbilityRegistry $abilities,
        private readonly ModuleRegistry $modules,
        private readonly TwoStepRule $twoStep,
        private readonly PersonPages $pages,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize('view-access-groups');

        $groups = AccessGroup::query()->withCount('members')->orderBy('name')->get();

        $current = $groups->whereNull('withdrawn_at')->values();
        $rule = $this->twoStep;

        return view('core::access-groups.index', [
            'groups' => $current,
            // Keys of groups whose members must use two-step log-in because of what the group may do.
            'locked' => $current->filter(fn (AccessGroup $g) => $rule->forGroup($g) !== [])->pluck('key')->all(),
            'withdrawn' => $groups->whereNotNull('withdrawn_at')->values(),
            'isAdmin' => $request->user()->actsAsSystemAdmin(),
        ]);
    }

    public function show(Request $request, string $group): View
    {
        Gate::authorize('view-access-groups');
        $group = $this->group($group);

        $ticked = $group->abilities()->pluck('ability')->all();
        $members = $group->members()->with('contact')->get()
            ->sortBy(fn (AccessGroupMember $m) => mb_strtolower($m->contact->list_name))->values();
        $canManage = $group->withdrawn_at === null && Gate::allows('manage-group-members');

        return view('core::access-groups.show', [
            'group' => $group,
            'byModule' => $this->byModule(),
            'ticked' => $ticked,
            'locked' => $this->twoStep->forGroup($group),
            'members' => $members,
            'twoStepIds' => TwoStepLogin::contactIdsWithCurrent($members->pluck('contact_id')),
            // Only a system admin ticks abilities or renames, and only on a current group.
            'mayChange' => $group->getAttribute('withdrawn_at') === null && $request->user()->actsAsSystemAdmin(),
            'canManage' => $canManage,
            // Each member's page, where the register draws one; nobody removes themselves.
            'memberPages' => $members->mapWithKeys(fn (AccessGroupMember $m) => [$m->contact_id => $this->pages->contact($m->contact_id)])->all(),
            'removable' => $canManage ? $members->pluck('contact_id')->reject(fn (int $id) => $id === $request->user()->id)->values()->all() : [],
            // Anyone with a log-in that is switched on who is not already in the group, and never the viewer themselves.
            'candidates' => $canManage ? WorkingLogin::constrain(Contact::offerable())
                ->whereIn('login', [LoginKind::User->value, LoginKind::SystemAdmin->value])
                ->whereNotIn('id', $members->pluck('contact_id'))
                ->where('id', '!=', $request->user()->id)
                ->orderBy('last_name')->orderBy('first_name')->get() : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->onlySystemAdmin($request);

        $data = $request->validate([
            'key' => ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/', 'not_in:none', Rule::unique('access_groups', 'key')],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
        ], [
            'key.required' => 'Give the group a key, such as garden-team.',
            'key.regex' => 'A key is small letters and digits in words joined by hyphens, such as garden-team.',
            'key.not_in' => 'The key none is kept for contacts without a log-in.',
            'key.unique' => 'Another access group, perhaps a withdrawn one, already has this key.',
            'name.required' => 'Give the group a name.',
        ]);

        $group = new AccessGroup([
            'key' => $data['key'],
            'name' => trim($data['name']),
            'description' => trim((string) ($data['description'] ?? '')),
        ]);
        $group->save();

        return redirect()->route('core.access-groups.show', $group->key)->with('status', "{$group->name} is made. Tick what it may do below.");
    }

    public function update(Request $request, string $group): RedirectResponse
    {
        $this->onlySystemAdmin($request);
        $group = $this->currentGroup($group);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
        ], ['name.required' => 'Give the group a name.']);

        $group->rename(trim($data['name']), trim((string) ($data['description'] ?? '')));

        return redirect()->route('core.access-groups.show', $group->key)->with('status', "{$group->name} is saved.");
    }

    public function withdraw(Request $request, string $group): RedirectResponse
    {
        $this->onlySystemAdmin($request);
        $group = $this->currentGroup($group);
        $reason = $this->validReason($request, 'Give a reason for withdrawing this group.');

        $group->withdraw($reason);

        return redirect()->route('core.access-groups.index')->with('status', "{$group->name} is withdrawn. Its members no longer have what it gave them.");
    }

    public function tick(Request $request, string $group): RedirectResponse
    {
        $this->onlySystemAdmin($request);
        $group = $this->currentGroup($group);
        $ability = $this->ability($request);

        try {
            DB::transaction(fn () => $group->tick($ability, $request->user()));
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['ability' => $e->getMessage()]);
        }

        return redirect()->to(route('core.access-groups.show', $group->key)."#ability-{$ability}")
            ->with('status', "{$group->name} may now: {$this->abilities->get($ability)?->label}.");
    }

    public function untick(Request $request, string $group): RedirectResponse
    {
        $this->onlySystemAdmin($request);
        $group = $this->currentGroup($group);
        $ability = $this->ability($request);
        $reason = $this->validReason($request, 'Give a reason for taking this away.');

        try {
            DB::transaction(fn () => $group->untick($ability, $request->user(), $reason));
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['ability' => $e->getMessage()]);
        }

        return redirect()->to(route('core.access-groups.show', $group->key)."#ability-{$ability}")
            ->with('status', "{$group->name} may no longer: ".($this->abilities->get($ability)?->label ?? $ability).'.');
    }

    /**
     * The tickable abilities by module, in the modules' order: Core, Register, then the switchable modules. A switched-off module's
     * abilities are listed too, marked, because a group keeps its ticks while the module is off.
     *
     * @return list<array{name: string, on: bool, abilities: list<AbilityDefinition>}>
     */
    private function byModule(): array
    {
        $names = [];
        foreach ($this->modules->all() as $key => $definition) {
            $names[$key] = $definition->name;
        }

        $out = [];
        foreach ($this->abilities->tickable() as $ability) {
            $out[$ability->module] ??= [
                'name' => $names[$ability->module] ?? ucfirst($ability->module),
                'on' => $this->modules->isOn($ability->module),
                'abilities' => [],
            ];
            $out[$ability->module]['abilities'][] = $ability;
        }

        // Known modules in their order, then any other.
        return array_values(array_merge(array_intersect_key(array_merge($names, $out), $out), $out));
    }

    private function onlySystemAdmin(Request $request): void
    {
        abort_unless($request->user()->actsAsSystemAdmin(), 403, 'Only a system admin can change access groups.');
    }

    /** A group by its key, withdrawn or not. */
    private function group(string $key): AccessGroup
    {
        return AccessGroup::query()->where('key', $key)->firstOrFail();
    }

    /** A group by its key that may still be changed. */
    private function currentGroup(string $key): AccessGroup
    {
        $group = $this->group($key);
        abort_if($group->withdrawn_at !== null, 422, "{$group->name} is withdrawn, so it cannot be changed.");

        return $group;
    }

    /** The ability key sent with a tick or untick. */
    private function ability(Request $request): string
    {
        return $request->validate(['ability' => ['required', 'string', 'max:100']], ['ability.*' => 'Pick an ability.'])['ability'];
    }
}
