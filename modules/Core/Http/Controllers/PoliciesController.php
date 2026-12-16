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
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyLookup;
use Modules\Core\Policies\PolicyRegistry;

class PoliciesController extends Controller
{
    public function __construct(private readonly PolicyLookup $lookup, private readonly PolicyRegistry $registry) {}

    public function index(): View
    {
        Gate::authorize('see-policies');

        $today = now()->toDateString();
        $rows = [];
        foreach ($this->lookup->listed() as $policy) {
            $rows[] = [
                'policy' => $policy,
                'inForce' => $policy->exists ? PolicyVersion::inForce($policy, $today) : null,
                'waiting' => $policy->exists ? $policy->versions()->where('status', PolicyVersion::ACCEPTED)->whereDate('in_effect_from', '>', $today)->orderBy('in_effect_from')->first() : null,
                'draft' => $policy->exists ? $policy->versions()->where('status', PolicyVersion::DRAFT)->first() : null,
            ];
        }

        return view('core::policies.index', ['rows' => $rows]);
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

        return redirect("/policies/{$key}")->with('status', "{$policy->title} created. Enter its first version as a draft.");
    }

    public function show(string $key): View
    {
        Gate::authorize('see-policies');
        $policy = $this->lookup->find($key);

        $today = now()->toDateString();
        $versions = $policy->exists ? $policy->versions()->orderByDesc('number')->get() : collect();
        $inForce = $policy->exists ? PolicyVersion::inForce($policy, $today) : null;
        $basis = $inForce ?? $versions->firstWhere('status', PolicyVersion::ACCEPTED);

        return view('core::policies.show', [
            'policy' => $policy,
            'versions' => $versions,
            'definitions' => $policy->kind === Policy::SETTINGS ? $this->registry->settingsOf($policy->key) : [],
            'prefill' => $basis?->values() ?? [],
            'inForce' => $inForce,
            'hasDraft' => $versions->contains('status', PolicyVersion::DRAFT),
            'people' => Contact::query()->whereIn('id', $versions->pluck('created_by')->merge($versions->pluck('reviewed_by'))->filter()->unique())->get()->keyBy('id'),
        ]);
    }

    public function update(Request $request, string $key): RedirectResponse
    {
        Gate::authorize('draft-policies');
        $policy = $this->lookup->find($key);

        $data = $this->validDetails($request);

        // Who signs decides who owes a signature. Once a version is accepted, one person may not change it
        // alone, unreviewed and undated (#177): that needs a ruling on how such a change is reviewed.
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

        return redirect("/policies/{$policy->key}")->with('status', 'The policy details were saved.');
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
