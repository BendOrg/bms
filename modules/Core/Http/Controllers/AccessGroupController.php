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
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Modules\ModuleRegistry;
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
    ) {}

    public function index()
    {
        Gate::authorize('view-access-groups');

        $groups = AccessGroup::query()->withCount('members')->orderBy('name')->get();

        $current = $groups->whereNull('withdrawn_at')->values();
        $rule = app(TwoStepRule::class);

        return view('core::access-groups.index', [
            'groups' => $current,
            // Keys of groups whose members must use two-step log-in because of what the group may do.
            'locked' => $current->filter(fn (AccessGroup $g) => $rule->forGroup($g) !== [])->pluck('key')->all(),
            'withdrawn' => $groups->whereNotNull('withdrawn_at')->values(),
        ]);
    }

    public function show(Request $request, string $group)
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
            'locked' => app(TwoStepRule::class)->forGroup($group),
            'members' => $members,
            'twoStepIds' => TwoStepLogin::contactIdsWithCurrent($members->pluck('contact_id')),
            'isAdmin' => $request->user()->isSystemAdmin(),
            'canManage' => $canManage,
            // Anyone with a log-in that is switched on who is not already in the group, and never the viewer themselves.
            'candidates' => $canManage ? Contact::offerable()
                ->whereIn('login', [LoginKind::User->value, LoginKind::SystemAdmin->value])
                ->where('active', true)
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

        return redirect("/access-groups/{$group->key}")->with('status', "{$group->name} is made. Tick what it may do below.");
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

        return redirect("/access-groups/{$group->key}")->with('status', "{$group->name} is saved.");
    }

    public function withdraw(Request $request, string $group): RedirectResponse
    {
        $this->onlySystemAdmin($request);
        $group = $this->currentGroup($group);
        $reason = $this->reason($request, 'Give a reason for withdrawing this group.');

        $group->withdraw($reason);

        return redirect('/access-groups')->with('status', "{$group->name} is withdrawn. Its members no longer have what it gave them.");
    }

    public function tick(Request $request, string $group): RedirectResponse
    {
        $this->onlySystemAdmin($request);
        $group = $this->currentGroup($group);
        $ability = (string) $request->input('ability');

        try {
            DB::transaction(fn () => $group->tick($ability, $request->user()));
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['ability' => $e->getMessage()]);
        }

        return redirect("/access-groups/{$group->key}#ability-{$ability}")
            ->with('status', "{$group->name} may now: {$this->abilities->get($ability)?->label}.");
    }

    public function untick(Request $request, string $group): RedirectResponse
    {
        $this->onlySystemAdmin($request);
        $group = $this->currentGroup($group);
        $ability = (string) $request->input('ability');
        $reason = $this->reason($request, 'Give a reason for taking this away.');

        try {
            DB::transaction(fn () => $group->untick($ability, $request->user(), $reason));
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['ability' => $e->getMessage()]);
        }

        return redirect("/access-groups/{$group->key}#ability-{$ability}")
            ->with('status', "{$group->name} may no longer: ".($this->abilities->get($ability)?->label ?? $ability).'.');
    }

    /**
     * The tickable abilities by module: Core, Register, then the switchable modules. A switched-off module's
     * abilities are listed too, marked, because a group keeps its ticks while the module is off.
     *
     * @return list<array{name: string, on: bool, abilities: list<AbilityDefinition>}>
     */
    private function byModule(): array
    {
        $names = ['core' => 'Core', 'register' => 'Register'];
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
        abort_unless($request->user()->isSystemAdmin(), 403, 'Only a system admin can change access groups.');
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

    /** The reason given, trimmed; none is refused with the message. */
    private function reason(Request $request, string $message): string
    {
        $reason = trim((string) $request->input('reason'));
        if ($reason === '' || mb_strlen($reason) > 200) {
            throw ValidationException::withMessages(['reason' => $reason === '' ? $message : 'Keep the reason to 200 characters.']);
        }

        return $reason;
    }
}
