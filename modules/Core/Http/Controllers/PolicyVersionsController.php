<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Modules\Core\Policies\PolicyDrafts;
use Modules\Core\Policies\PolicyLookup;
use Modules\Core\Policies\VersionPage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PolicyVersionsController extends Controller
{
    public function __construct(
        private readonly PolicyLookup $lookup,
        private readonly PolicyDrafts $drafts,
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

    public function show(Request $request, string $key, string $number, VersionPage $page): View
    {
        Gate::authorize('see-policies');
        $policy = $this->lookup->find($key);

        return view('core::policies.version', $page->data($policy, $this->lookup->version($policy, $number), $request->user()));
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
}
