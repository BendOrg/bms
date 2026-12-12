@extends('layouts.app')
@section('title', $policy->title)
@section('content')
    <p class="text-sm text-bend-soft"><a href="/policies" class="text-bend-teal underline">Policies</a> › {{ $policy->title }}</p>
    <x-page-heading>{{ $policy->title }}</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any() && old('form') === null)
        <x-flash warn>{{ $errors->first() }}</x-flash>
    @endif
    @if ($policy->description !== '')<p class="mb-3 text-sm text-bend-soft">{{ $policy->description }}</p>@endif
    <p class="mb-4 text-sm">
        @if ($inForce)
            In force: <strong>Version {{ $inForce->number }}</strong>, from {{ $inForce->in_effect_from->format('j M Y') }}.
        @else
            <x-badge kind="warn">no version in force</x-badge>
        @endif
        @if ($policy->signed_by !== 'nobody')
            Signed by {{ ['everyone' => 'every resident and carer', 'invoice_recipients' => 'the person who receives the household\'s bills'][$policy->signed_by] }}.
        @endif
    </p>

    <p class="mt-4 mb-3 text-sm print:hidden"><button type="button" data-sections-toggle class="text-bend-teal underline">Open all</button></p>

    @can('draft-policies')
        @php($editFailed = $errors->any() && old('form') === 'edit')
        <x-collapsible-section tone="teal" id="edit-policy" :open="$editFailed">
            <x-slot:heading>Edit</x-slot:heading>
            <form method="POST" action="/policies/{{ $policy->key }}" @if ($editFailed) data-return-here @endif class="flex max-w-xl flex-col gap-3">
                @csrf @method('PATCH')
                <input type="hidden" name="form" value="edit">
                @if ($policy->kind === 'document')
                    <x-input name="title" label="Title" required maxlength="80" full :value="$editFailed ? old('title') : $policy->title" :error="$editFailed ? $errors->first('title') : null" />
                @endif
                <x-input name="description" type="textarea" label="Description" maxlength="1000" rows="3" full :error="$editFailed ? $errors->first('description') : null">{{ $editFailed ? old('description') : $policy->description }}</x-input>
                @if ($policy->kind === 'document')
                    @php($signedNow = $editFailed ? old('signed_by') : $policy->signed_by)
                    <x-input name="signed_by" type="select" label="Who signs it" :error="$editFailed ? $errors->first('signed_by') : null">
                        @foreach (['nobody' => 'Nobody signs it', 'everyone' => 'Every resident and carer', 'invoice_recipients' => 'The person who receives a household\'s bills'] as $value => $label)
                            <option value="{{ $value }}" @selected($signedNow === $value)>{{ $label }}</option>
                        @endforeach
                    </x-input>
                @endif
                <div><x-button>Save</x-button></div>
            </form>
        </x-collapsible-section>

        @php($draftFailed = $errors->any() && old('form') === 'draft')
        <x-collapsible-section tone="orange" id="new-draft" :open="$draftFailed">
            <x-slot:heading>New draft</x-slot:heading>
            @if ($hasDraft && ! $draftFailed)
                <p class="text-sm text-bend-soft">This policy already has a draft. Withdraw or review it before entering another.</p>
            @else
                @if ($inForce)<p class="mb-3 text-sm text-bend-soft">The values start as version {{ $inForce->number }}, which is in force today. Change what is changing.</p>@endif
                @include('core::policies._draft-form', ['failed' => $draftFailed])
            @endif
        </x-collapsible-section>
    @endcan

    <x-collapsible-section tone="leaf" id="versions" :summary="$versions->count().' '.Str::plural('version', $versions->count())">
        <x-slot:heading>Versions</x-slot:heading>
        @if ($versions->isEmpty())
            <p class="text-sm text-bend-soft">No versions yet.</p>
        @else
            <x-table>
                <thead><tr><th>Version</th><th>Status</th><th>Adopted</th><th>In effect from</th><th>Accepted</th><th>Entered by</th><th>Reviewed by</th><th>Decision</th><th></th></tr></thead>
                <tbody>
                    @foreach ($versions as $version)
                        <tr id="version-{{ $version->number }}">
                            <td><a href="/policies/{{ $policy->key }}/versions/{{ $version->number }}" class="text-bend-teal underline">Version {{ $version->number }}</a></td>
                            <td>
                                <x-badge :kind="$version->status === 'accepted' ? 'signed' : ($version->status === 'draft' ? 'warn' : 'muted')">{{ ucfirst($version->status) }}</x-badge>
                                @if ($version->status_reason)<br><span class="text-bend-soft">{{ $version->status_reason }}</span>@endif
                            </td>
                            <td>{{ $version->adopted_on->format('j M Y') }}, {{ $version->adopted_by }}</td>
                            <td>{{ $version->in_effect_from->format('j M Y') }}</td>
                            <td>{{ $version->accepted_on?->format('j M Y') }}</td>
                            <td>{{ $people[$version->created_by]->name ?? '' }}</td>
                            <td>{{ $people[$version->reviewed_by]->name ?? '' }}</td>
                            <td>{{ $version->note }}</td>
                            <td>@if ($version->file_path)<a href="/policies/{{ $policy->key }}/versions/{{ $version->number }}/file" class="text-bend-teal underline">PDF</a>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </x-collapsible-section>
@endsection
