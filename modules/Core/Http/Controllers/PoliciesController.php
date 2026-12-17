<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyDrafts;
use Modules\Core\Policies\PolicyLookup;
use Modules\Core\Settings\SettingRegistry;
use Modules\Core\Support\BendDate;

class PoliciesController extends Controller
{
    public function __construct(
        private readonly PolicyLookup $lookup,
        private readonly SettingRegistry $settings,
        private readonly ModuleRegistry $modules,
    ) {}

    public function index(): View
    {
        Gate::authorize('see-policies');

        $today = BendDate::todayString();
        $policies = $this->lookup->listed();
        // Every accepted version and draft of the listed policies in one query, grouped by policy (#178).
        $versions = PolicyVersion::query()
            ->whereIn('policy_id', collect($policies)->filter(fn (Policy $p) => $p->exists)->pluck('id'))
            ->whereIn('status', [PolicyVersion::ACCEPTED, PolicyVersion::DRAFT])
            ->orderBy('in_effect_from')->orderBy('id')
            ->get()->groupBy('policy_id');

        $rows = [];
        foreach ($policies as $policy) {
            $mine = $versions->get($policy->id, collect());
            $accepted = $mine->where('status', PolicyVersion::ACCEPTED);
            $rows[] = [
                'policy' => $policy,
                // As PolicyVersion::inForce: the latest start on or before today, the newest on a tie.
                'inForce' => $accepted->filter(fn (PolicyVersion $v) => $v->in_effect_from->toDateString() <= $today)->last(),
                'waiting' => $accepted->first(fn (PolicyVersion $v) => $v->in_effect_from->toDateString() > $today),
                'draft' => $mine->firstWhere('status', PolicyVersion::DRAFT),
            ];
        }

        return view('core::policies.index', ['rows' => $rows, 'modules' => $this->modules->all(), 'signedByChoices' => PolicyDefinition::SIGNED_BY_CHOICES]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('draft-policies');

        $data = $this->validDetails($request);

        $key = 'doc-'.Str::slug($data['title']);
        if (strlen($key) <= 4 || strlen($key) > 60) {
            throw ValidationException::withMessages(['title' => 'Use a title with letters or numbers, short enough to make a name for the policy.']);
        }
        $duplicate = ValidationException::withMessages(['title' => 'A policy with this name already exists.']);
        if (Policy::query()->where('key', $key)->exists()) {
            throw $duplicate;
        }

        $policy = new Policy;
        $policy->key = $key;
        $policy->kind = Policy::DOCUMENT;
        $policy->title = trim($data['title']);
        $policy->description = trim((string) ($data['description'] ?? ''));
        $policy->signed_by = $data['signed_by'];
        $policy->module = null;
        try {
            $policy->save();
        } catch (UniqueConstraintViolationException) {
            throw $duplicate;
        }

        return redirect()->route('core.policies.show', $key)->with('status', "{$policy->title} created. Enter its first version as a draft.");
    }

    public function show(string $key): View
    {
        Gate::authorize('see-policies');
        $policy = $this->lookup->find($key);

        $today = BendDate::todayString();
        $versions = $policy->exists ? $policy->versions()->orderByDesc('number')->get() : collect();
        $inForce = $policy->exists ? PolicyVersion::inForce($policy, $today) : null;
        $basis = $inForce ?? $versions->firstWhere('status', PolicyVersion::ACCEPTED);

        return view('core::policies.show', [
            'policy' => $policy,
            'versions' => $versions,
            'definitions' => $policy->kind === Policy::SETTINGS ? $this->settings->forPolicy($policy->key) : [],
            'modules' => $this->modules->all(),
            'prefill' => $basis?->values() ?? [],
            'inForce' => $inForce,
            'hasDraft' => $versions->contains('status', PolicyVersion::DRAFT),
            'signedByChoices' => PolicyDefinition::SIGNED_BY_CHOICES,
            // Only a policy's first version may start in the past: the earliest day a draft may take effect.
            'earliestInEffect' => PolicyDrafts::mayStartInPast($policy) ? null : $today,
            'people' => Contact::query()->whereIn('id', $versions->pluck('created_by')->merge($versions->pluck('reviewed_by'))->filter()->unique())->get()->keyBy('id'),
        ]);
    }

    public function update(Request $request, string $key): RedirectResponse
    {
        Gate::authorize('draft-policies');
        $policy = $this->lookup->find($key);

        $data = $this->validDetails($request);

        // Who signs decides who owes a signature. Once a version is accepted it can never change: ruled
        // out on 17 Dec 2026 (#177).
        if ($policy->exists && $data['signed_by'] !== $policy->signed_by
            && $policy->versions()->where('status', PolicyVersion::ACCEPTED)->exists()) {
            throw ValidationException::withMessages(['signed_by' => 'Who signs this policy cannot change once a version of it is accepted.']);
        }

        // The declaration in code only gives the starting values; from here the row is ours to change.
        $policy = $this->lookup->save($policy);
        $policy->title = trim($data['title']);
        $policy->description = trim((string) ($data['description'] ?? ''));
        $policy->signed_by = $data['signed_by'];
        $policy->save();

        return redirect()->route('core.policies.show', $policy->key)->with('status', 'The policy details were saved.');
    }

    /**
     * A policy's title, description and who signs it, as the new-policy and the details forms send them.
     *
     * @return array{title: string, description?: ?string, signed_by: string}
     */
    private function validDetails(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'signed_by' => ['required', Rule::in(PolicyDefinition::SIGNED_BY)],
        ], [
            'title.required' => 'Give the policy a title.',
            'title.max' => 'The title can be at most 80 characters.',
            'signed_by.required' => 'Say who signs it.',
            'signed_by.in' => 'Choose who signs it from the list.',
        ]);
    }
}
