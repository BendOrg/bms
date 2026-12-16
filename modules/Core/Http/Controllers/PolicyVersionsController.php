<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Policies\PolicyDrafts;
use Modules\Core\Policies\PolicyLookup;
use Modules\Core\Settings\SettingRegistry;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PolicyVersionsController extends Controller
{
    public function __construct(
        private readonly PolicyLookup $lookup,
        private readonly PolicyDrafts $drafts,
        private readonly SettingRegistry $settings,
        private readonly ModuleRegistry $modules,
    ) {}

    public function draft(Request $request, string $key): RedirectResponse
    {
        Gate::authorize('draft-policies');
        $policy = $this->lookup->save($this->lookup->find($key));

        $values = $request->input('values', []);
        $version = $this->drafts->draft(
            $policy,
            $request->only(['adopted_on', 'adopted_by', 'in_effect_from', 'note']),
            is_array($values) ? $values : [],
            $request->file('file'),
            $request->user(),
        );

        return redirect()->route('core.policies.versions.show', ['key' => $policy->key, 'number' => $version->number])->with('status', 'The draft was saved. Someone else must review it.');
    }

    public function show(Request $request, string $key, string $number): View
    {
        Gate::authorize('see-policies');
        $policy = $this->lookup->find($key);
        $version = $this->lookup->version($policy, $number);

        $ids = collect([$version->created_by, $version->reviewed_by])->filter();

        return view('core::policies.version', [
            'policy' => $policy,
            'version' => $version,
            'values' => $version->values(),
            'groups' => $policy->kind === Policy::SETTINGS ? $this->grouped($policy->key) : [],
            'people' => Contact::query()->whereIn('id', $ids)->get()->keyBy('id'),
            'modules' => $this->modules->all(),
            'canReview' => $this->drafts->mayReview($version, $request->user()),
            'canWithdraw' => $this->drafts->mayWithdraw($version, $request->user()),
            // Someone who may review, looking at their own draft: told why they cannot.
            'ownDraftToReview' => $version->status === PolicyVersion::DRAFT && Gate::allows('review-policies') && (int) $version->created_by === (int) $request->user()->id,
        ]);
    }

    public function accept(Request $request, string $key, string $number): RedirectResponse
    {
        Gate::authorize('review-policies');
        $version = $this->lookup->version($this->lookup->find($key), $number);
        $this->drafts->accept($version, $request->user());

        return redirect()->route('core.policies.versions.show', ['key' => $key, 'number' => $version->number])->with('status', 'The draft was accepted.');
    }

    public function reject(Request $request, string $key, string $number): RedirectResponse
    {
        Gate::authorize('review-policies');
        $version = $this->lookup->version($this->lookup->find($key), $number);
        $this->drafts->reject($version, $request->user(), $this->validReason($request, 'Give a reason for rejecting this draft.', max: 255));

        return redirect()->route('core.policies.versions.show', ['key' => $key, 'number' => $version->number])->with('status', 'The draft was rejected.');
    }

    public function withdraw(Request $request, string $key, string $number): RedirectResponse
    {
        Gate::authorize('draft-policies');
        $version = $this->lookup->version($this->lookup->find($key), $number);
        $this->drafts->withdraw($version, $request->user(), $this->validReason($request, 'Give a reason for withdrawing this version.', max: 255));

        return redirect()->route('core.policies.versions.show', ['key' => $key, 'number' => $version->number])->with('status', 'The version was withdrawn.');
    }

    public function file(string $key, string $number): StreamedResponse
    {
        Gate::authorize('see-policies');
        $version = $this->lookup->version($this->lookup->find($key), $number);
        abort_if($version->file_path === null || ! Storage::disk('local')->exists($version->file_path), 404);

        return Storage::disk('local')->response($version->file_path, "{$key}-version-{$version->number}.pdf", ['Content-Type' => 'application/pdf']);
    }

    /** Setting definitions of a policy grouped by module, as the old settings page grouped them. */
    private function grouped(string $policyKey): array
    {
        $groups = [];
        foreach ($this->settings->forPolicy($policyKey) as $definition) {
            $groups[$definition->module][] = $definition;
        }

        return $groups;
    }
}
