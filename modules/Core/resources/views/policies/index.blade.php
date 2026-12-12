@extends('layouts.app')
@section('title', 'Policies')
@section('content')
    <x-page-heading>Policies</x-page-heading>
    <p class="mb-6 text-sm text-bend-soft">Each policy is a numbered set of versions. A new version is entered as a draft, reviewed by someone else, and takes effect on its date. Nothing is edited or deleted: a wrong version is withdrawn with a reason.</p>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any() && old('form') !== 'new-policy')
        <x-flash warn>{{ $errors->first() }}</x-flash>
    @endif

    <div class="mb-8 flex flex-col gap-4">
        @foreach ($rows as $row)
            @php
                $policy = $row['policy'];
                $modules = app(\Modules\Core\Modules\ModuleRegistry::class)->all();
            @endphp
            <x-card :tone="$policy->kind === 'document' ? 'amber' : 'teal'" id="policy-{{ $policy->key }}">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 class="text-lg font-semibold text-bend-teal-dark"><a href="/policies/{{ $policy->key }}" class="underline">{{ $policy->title }}</a></h3>
                    @if ($policy->kind === 'settings')
                        <x-badge kind="muted">{{ $modules[$policy->module]->name ?? ucfirst((string) $policy->module) }}</x-badge>
                    @else
                        <x-badge kind="muted">document</x-badge>
                    @endif
                </div>
                @if ($policy->description !== '')<p class="mt-1 text-sm text-bend-soft">{{ $policy->description }}</p>@endif
                <ul class="mt-2 text-sm">
                    <li>
                        @if ($row['inForce'])
                            In force: <strong>Version {{ $row['inForce']->number }}</strong>, from {{ $row['inForce']->in_effect_from->format('j M Y') }}
                        @else
                            <x-badge kind="warn">no version in force</x-badge>
                        @endif
                    </li>
                    @if ($row['waiting'])
                        <li>Version {{ $row['waiting']->number }} takes effect {{ $row['waiting']->in_effect_from->format('j M Y') }}</li>
                    @endif
                    @if ($row['draft'])
                        <li><a href="/policies/{{ $policy->key }}/versions/{{ $row['draft']->number }}" class="text-bend-teal underline">Draft: version {{ $row['draft']->number }}</a> waits for review</li>
                    @endif
                </ul>
            </x-card>
        @endforeach
    </div>

    @can('draft-policies')
        @php($failed = $errors->any() && old('form') === 'new-policy')
        <x-collapsible-section tone="amber" id="new-policy" :open="$failed">
            <x-slot:heading>New policy</x-slot:heading>
            <p class="mb-3 text-sm text-bend-soft">For a policy that is a document, such as the pet policy. Give it a title and say who signs it; its first version is entered as a draft with the file.</p>
            <form method="POST" action="/policies" @if ($failed) data-return-here @endif class="flex max-w-xl flex-col gap-3">
                @csrf
                <input type="hidden" name="form" value="new-policy">
                <x-input name="title" label="Title" required maxlength="80" full :value="$failed ? old('title') : ''" :error="$failed ? $errors->first('title') : null" />
                <x-input name="description" type="textarea" label="Description" maxlength="1000" rows="3" full :error="$failed ? $errors->first('description') : null">{{ $failed ? old('description') : '' }}</x-input>
                <x-input name="signed_by" type="select" label="Who signs it" :error="$failed ? $errors->first('signed_by') : null">
                    @foreach (['nobody' => 'Nobody signs it', 'everyone' => 'Every resident and carer', 'invoice_recipients' => 'The person who receives a household\'s bills'] as $value => $label)
                        <option value="{{ $value }}" @selected($failed && old('signed_by') === $value)>{{ $label }}</option>
                    @endforeach
                </x-input>
                <div><x-button>Create policy</x-button></div>
            </form>
        </x-collapsible-section>
    @endcan
@endsection
