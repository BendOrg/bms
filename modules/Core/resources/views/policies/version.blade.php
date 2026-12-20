@extends('layouts.app')
@section('title', $policy->title.', version '.$version->number)
@section('content')
    <x-breadcrumb :trail="[['Policies', route('core.policies.index', [], false)], [$policy->title, route('core.policies.show', $policy->key, false)]]">Version {{ $version->number }}</x-breadcrumb>
    <x-page-heading>{{ $policy->title }}, version {{ $version->number }}</x-page-heading>

    <x-card :tone="$version->status === 'accepted' ? 'leaf' : 'amber'" class="mb-4">
        <p><x-badge :kind="$statusBadge">{{ ucfirst($version->status) }}</x-badge>
            @if ($version->accepted_on) on @date($version->accepted_on)@endif</p>
        @if ($version->status_reason)<p class="mt-1 text-sm">Reason: {{ $version->status_reason }}</p>@endif
        <dl class="mt-3 grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[max-content_1fr]">
            <dt class="text-muted">Adopted</dt><dd>@date($version->adopted_on) by {{ $version->adopted_by }}</dd>
            <dt class="text-muted">In effect from</dt><dd>@date($version->in_effect_from)</dd>
            <dt class="text-muted">Decision</dt><dd>{{ $version->note }}</dd>
            <dt class="text-muted">Entered by</dt><dd>{{ $enteredBy ?? 'Not recorded' }}</dd>
            <dt class="text-muted">Reviewed by</dt><dd>{{ $reviewedBy ?? 'Not reviewed' }}</dd>
            @if ($version->file_path)
                <dt class="text-muted">File</dt><dd><a href="{{ route('core.policies.versions.file', ['key' => $policy->key, 'number' => $version->number], false) }}">Download the PDF</a></dd>
            @endif
        </dl>
    </x-card>

    @if ($canReview || $canWithdraw)
        <div class="mb-4 flex flex-wrap items-start gap-3 print:hidden">
            @if ($canReview)
                <form method="POST" action="{{ route('core.policies.versions.accept', ['key' => $policy->key, 'number' => $version->number], false) }}">
                    @csrf
                    <x-button>Accept</x-button>
                </form>
                <x-dialog id="reject-version" title="Reject" trigger="Reject" button>
                    <form method="POST" action="{{ route('core.policies.versions.reject', ['key' => $policy->key, 'number' => $version->number], false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="reject-version">
                        <x-field name="reason" personal-note label="Why is it rejected?" required maxlength="255" full value="" :returned="old('dialog') === 'reject-version'" />
                        <x-form-actions>
                            <x-button variant="danger" size="sm">Reject</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            @endif
            @if ($canWithdraw)
                <x-dialog id="withdraw-version" title="{{ $version->status === 'draft' ? 'Withdraw draft' : 'Withdraw version' }}" trigger="Withdraw" button>
                    <form method="POST" action="{{ route('core.policies.versions.withdraw', ['key' => $policy->key, 'number' => $version->number], false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="withdraw-version">
                        <x-field name="reason" personal-note label="Why is it withdrawn?" required maxlength="255" full value="" :returned="old('dialog') === 'withdraw-version'" />
                        <x-form-actions>
                            <x-button variant="danger" size="sm">{{ $version->status === 'draft' ? 'Withdraw draft' : 'Withdraw version' }}</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            @endif
        </div>
    @endif
    @if (! $canReview && $ownDraftToReview)
        <x-help class="mb-4">You entered this draft, so someone else must review it.</x-help>
    @endif

    <p class="mt-4 mb-3 print:hidden"><x-button type="button" variant="secondary" size="sm" data-sections-toggle>Open all</x-button></p>

    @if ($policy->kind === 'settings')
        <x-collapsible-section tone="teal" id="values" :summary="count($values).' '.Str::plural('setting', count($values))">
            <x-slot:heading>Values</x-slot:heading>
            @foreach ($groups as $module => $definitions)
                <x-heading level="3" size="caps" class="mb-2">{{ $modules[$module]->name ?? ucfirst($module) }}</x-heading>
                @foreach ($definitions as $def)
                    <x-card tone="teal" class="mb-3" id="setting-{{ $def->key }}">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <x-heading level="4" size="base">{{ $def->label }} <code class="text-xs font-normal text-muted">{{ $def->key }}</code></x-heading>
                            <span class="text-sm">
                                @if (! array_key_exists($def->key, $values))<x-badge kind="warn">not in this version</x-badge>
                                @elseif ($values[$def->key] === '')<span class="text-muted">empty{{ $def->blank !== '' ? ' ('.$def->blank.')' : '' }}</span>
                                @else<strong>{{ $values[$def->key] }}</strong>@endif
                            </span>
                        </div>
                        @if ($def->help !== '')<x-help class="mt-1">{{ $def->help }}</x-help>@endif
                    </x-card>
                @endforeach
            @endforeach
        </x-collapsible-section>
    @endif
@endsection
