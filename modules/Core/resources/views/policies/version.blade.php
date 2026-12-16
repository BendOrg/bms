@extends('layouts.app')
@section('title', $policy->title.', version '.$version->number)
@section('content')
    @php
        $badge = $version->status === 'accepted' ? 'signed' : ($version->status === 'draft' ? 'warn' : 'muted');
        $failed = $errors->any();
    @endphp
    <p class="text-sm text-bend-soft"><a href="{{ route('core.policies.index', [], false) }}">Policies</a> › <a href="{{ route('core.policies.show', $policy->key, false) }}">{{ $policy->title }}</a> › Version {{ $version->number }}</p>
    <x-page-heading>{{ $policy->title }}, version {{ $version->number }}</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->has('draft'))
        <x-flash kind="error">{{ $errors->first('draft') }}</x-flash>
    @endif

    <x-card :tone="$version->status === 'accepted' ? 'leaf' : 'amber'" class="mb-4">
        <p><x-badge :kind="$badge">{{ ucfirst($version->status) }}</x-badge>
            @if ($version->accepted_on) on @date($version->accepted_on)@endif</p>
        @if ($version->status_reason)<p class="mt-1 text-sm">Reason: {{ $version->status_reason }}</p>@endif
        <dl class="mt-3 grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[max-content_1fr]">
            <dt class="text-bend-soft">Adopted</dt><dd>@date($version->adopted_on) by {{ $version->adopted_by }}</dd>
            <dt class="text-bend-soft">In effect from</dt><dd>@date($version->in_effect_from)</dd>
            <dt class="text-bend-soft">Decision</dt><dd>{{ $version->note }}</dd>
            <dt class="text-bend-soft">Entered by</dt><dd>{{ $people[$version->created_by]->name ?? 'Not recorded' }}</dd>
            <dt class="text-bend-soft">Reviewed by</dt><dd>{{ $people[$version->reviewed_by]->name ?? 'Not reviewed' }}</dd>
            @if ($version->file_path)
                <dt class="text-bend-soft">File</dt><dd><a href="{{ route('core.policies.versions.file', ['key' => $policy->key, 'number' => $version->number], false) }}">Download the PDF</a></dd>
            @endif
        </dl>
    </x-card>

    @if ($canReview)
        <div class="mb-4 flex flex-wrap items-start gap-3 print:hidden">
            <form method="POST" action="{{ route('core.policies.versions.accept', ['key' => $policy->key, 'number' => $version->number], false) }}">
                @csrf
                <x-button>Accept</x-button>
            </form>
        </div>
    @elseif ($ownDraftToReview)
        <p class="mb-4 text-sm text-bend-soft">You entered this draft, so someone else must review it.</p>
    @endif

    <p class="mt-4 mb-3 text-sm print:hidden"><button type="button" data-sections-toggle class="text-bend-teal underline">Open all</button></p>

    @if ($canReview)
        @php($rejectFailed = $failed && old('form') === 'reject')
        <x-collapsible-section tone="orange" id="reject" :open="$rejectFailed">
            <x-slot:heading>Reject</x-slot:heading>
            <form method="POST" action="{{ route('core.policies.versions.reject', ['key' => $policy->key, 'number' => $version->number], false) }}" @if ($rejectFailed) data-return-here @endif class="flex max-w-xl flex-col gap-3">
                @csrf
                <input type="hidden" name="form" value="reject">
                <x-field name="reason" personal-note label="Why is it rejected?" required maxlength="255" full :value="$rejectFailed ? old('reason') : ''" :error="$rejectFailed ? $errors->first('reason') : null" :old="false" />
                <div><x-button variant="danger">Reject</x-button></div>
            </form>
        </x-collapsible-section>
    @endif

    @if ($canWithdraw)
        @php($withdrawFailed = $failed && old('form') === 'withdraw')
        <x-collapsible-section tone="amber" id="withdraw" :open="$withdrawFailed">
            <x-slot:heading>{{ $version->status === 'draft' ? 'Withdraw draft' : 'Withdraw version' }}</x-slot:heading>
            <form method="POST" action="{{ route('core.policies.versions.withdraw', ['key' => $policy->key, 'number' => $version->number], false) }}" @if ($withdrawFailed) data-return-here @endif class="flex max-w-xl flex-col gap-3">
                @csrf
                <input type="hidden" name="form" value="withdraw">
                <x-field name="reason" personal-note label="Why is it withdrawn?" required maxlength="255" full :value="$withdrawFailed ? old('reason') : ''" :error="$withdrawFailed ? $errors->first('reason') : null" :old="false" />
                <div><x-button variant="danger">{{ $version->status === 'draft' ? 'Withdraw draft' : 'Withdraw version' }}</x-button></div>
            </form>
        </x-collapsible-section>
    @endif

    @if ($policy->kind === 'settings')
        <x-collapsible-section tone="teal" id="values" :summary="count($values).' '.Str::plural('setting', count($values))">
            <x-slot:heading>Values</x-slot:heading>
            @foreach ($groups as $module => $definitions)
                <h3 class="mb-2 text-sm font-semibold tracking-wide text-bend-teal-dark uppercase">{{ $modules[$module]->name ?? ucfirst($module) }}</h3>
                @foreach ($definitions as $def)
                    <x-card tone="teal" class="mb-3" id="setting-{{ $def->key }}">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <h4 class="text-base font-semibold text-bend-teal-dark">{{ $def->label }} <code class="text-xs font-normal text-bend-soft">{{ $def->key }}</code></h4>
                            <span class="text-sm">
                                @if (! array_key_exists($def->key, $values))<x-badge kind="warn">not in this version</x-badge>
                                @elseif ($values[$def->key] === '')<span class="text-bend-soft">empty{{ $def->blank !== '' ? ' ('.$def->blank.')' : '' }}</span>
                                @else<strong>{{ $values[$def->key] }}</strong>@endif
                            </span>
                        </div>
                        @if ($def->help !== '')<p class="mt-1 text-sm text-bend-soft">{{ $def->help }}</p>@endif
                    </x-card>
                @endforeach
            @endforeach
        </x-collapsible-section>
    @endif
@endsection
