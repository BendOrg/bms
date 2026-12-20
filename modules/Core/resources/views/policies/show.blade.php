@extends('layouts.app')
@section('title', $policy->title)
@section('content')
    <x-breadcrumb :trail="[['Policies', route('core.policies.index', [], false)]]">{{ $policy->title }}</x-breadcrumb>
    <x-page-heading>{{ $policy->title }}</x-page-heading>
    @if ($policy->description !== '')<x-help class="mb-3">{{ $policy->description }}</x-help>@endif
    <p class="mb-4 text-sm">
        @if ($inForce)
            In force: <strong>Version {{ $inForce->number }}</strong>, from @date($inForce->in_effect_from).
        @else
            <x-badge kind="warn">no version in force</x-badge>
        @endif
        @if ($policy->signedByPhrase() !== null)
            Signed by {{ $policy->signedByPhrase() }}.
        @endif
    </p>

    @can('draft-policies')
        <div class="mb-3 flex flex-wrap gap-2 print:hidden">
            <x-dialog id="edit-policy" title="Edit the policy" trigger="Edit" button>
                <form method="POST" action="{{ route('core.policies.update', $policy->key, false) }}" class="flex flex-col gap-3">
                    @csrf @method('PATCH')
                    <input type="hidden" name="dialog" value="edit-policy">
                    <x-field name="title" label="Title" required maxlength="80" full :value="$policy->title" :returned="old('dialog') === 'edit-policy'" />
                    <x-field name="description" type="textarea" label="Description" optional maxlength="1000" rows="3" full :value="$policy->description" :returned="old('dialog') === 'edit-policy'" />
                    <x-field name="signed_by" type="select" label="Who signs it" required full :returned="old('dialog') === 'edit-policy'">
                        @foreach ($signedByChoices as $value => $label)
                            <option value="{{ $value }}" @selected((old('dialog') === 'edit-policy' ? old('signed_by') : $policy->signed_by) === $value)>{{ $label }}</option>
                        @endforeach
                    </x-field>
                    <x-form-actions>
                        <x-button size="sm">Save</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endcan

    <p class="mt-4 mb-3 print:hidden"><x-button type="button" variant="secondary" size="sm" data-sections-toggle>Open all</x-button></p>

    @can('draft-policies')
        @php($draftFailed = $errors->any() && old('form') === 'draft')
        <x-collapsible-section tone="orange" id="new-draft" :open="$draftFailed">
            <x-slot:heading>New draft</x-slot:heading>
            @if ($hasDraft && ! $draftFailed)
                <x-help>This policy already has a draft. Withdraw or review it before entering another.</x-help>
            @else
                @if ($inForce)<x-help class="mb-3">The values start as version {{ $inForce->number }}, which is in force today. Change what is changing.</x-help>@endif
                @include('core::policies._draft-form', ['failed' => $draftFailed])
            @endif
        </x-collapsible-section>
    @endcan

    <x-collapsible-section tone="leaf" id="versions" :summary="$versions->count().' '.Str::plural('version', $versions->count())">
        <x-slot:heading id="versions-heading">Versions</x-slot:heading>
        @if ($versions->isEmpty())
            <x-empty>No versions yet.</x-empty>
        @else
            <x-table labelledby="versions-heading">
                <thead><tr><th>Version</th><th>Status</th><th>Adopted</th><th>In effect from</th><th>Accepted</th><th>Entered by</th><th>Reviewed by</th><th>Decision</th><th></th></tr></thead>
                <tbody>
                    @foreach ($versions as $version)
                        <tr id="version-{{ $version->number }}">
                            <td><a href="{{ route('core.policies.versions.show', ['key' => $policy->key, 'number' => $version->number], false) }}">Version {{ $version->number }}</a></td>
                            <td>
                                <x-badge :kind="$version->status === 'accepted' ? 'signed' : ($version->status === 'draft' ? 'warn' : 'muted')">{{ ucfirst($version->status) }}</x-badge>
                                @if ($version->status_reason)<br><span class="text-muted">{{ $version->status_reason }}</span>@endif
                            </td>
                            <td>@date($version->adopted_on), {{ $version->adopted_by }}</td>
                            <td>@date($version->in_effect_from)</td>
                            <td>@date($version->accepted_on)</td>
                            <td>{{ $people[$version->created_by]->name ?? '' }}</td>
                            <td>{{ $people[$version->reviewed_by]->name ?? '' }}</td>
                            <td>{{ $version->note }}</td>
                            <td>@if ($version->file_path)<a href="{{ route('core.policies.versions.file', ['key' => $policy->key, 'number' => $version->number], false) }}">PDF</a>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </x-collapsible-section>
@endsection
