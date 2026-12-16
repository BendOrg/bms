@extends('layouts.app')
@section('title', 'Modules')
@section('content')
    <x-page-heading>Modules</x-page-heading>
    <x-help class="mb-6">A module that is switched off is gone from the menu, its pages, its permissions and its settings. Nothing is deleted: switching it on again shows everything as it was.</x-help>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <div class="mb-8 flex flex-col gap-4">
        <x-card tone="leaf">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <x-card-title>Core</x-card-title>
                <x-badge kind="muted">always on</x-badge>
            </div>
            <x-help class="mt-1">Log-ins, access groups, settings, audit trail</x-help>
        </x-card>
        <x-card tone="leaf">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <x-card-title>Register</x-card-title>
                <x-badge kind="muted">always on</x-badge>
            </div>
            <x-help class="mt-1">Lots, households, contacts</x-help>
        </x-card>

        @foreach ($modules as $key => $module)
            @php
                $isOn = $on[$key];
                $failed = $errors->any() && old('module') === $key;
                $lower = mb_strtolower($module->name);
            @endphp
            <x-card :tone="$isOn ? 'leaf' : 'amber'" id="module-{{ $key }}">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <x-card-title>{{ $module->name }}</x-card-title>
                    <x-badge :kind="$isOn ? 'signed' : 'warn'">{{ $isOn ? 'On' : 'Off' }}</x-badge>
                </div>
                <x-help class="mt-1">{{ $module->description }}</x-help>

                @can('switch-modules')
                    @if ($isOn)
                        <details data-section data-switch-off @if ($failed) open @endif class="mt-3 rounded-lg border border-bend-line bg-white/60 print:hidden">
                            <summary class="cursor-pointer px-3 py-2 text-sm font-semibold text-bend-teal focus-visible:outline-2 focus-visible:outline-bend-teal">Switch off…</summary>
                            <form method="POST" action="{{ route('core.modules.switch', $key, false) }}" @if ($failed) data-return-here @endif class="flex flex-col gap-3 px-3 pb-3">
                                @csrf
                                <input type="hidden" name="state" value="off">
                                <input type="hidden" name="module" value="{{ $key }}">
                                <p class="text-sm">Switching {{ $lower }} off hides all of this for everyone:</p>
                                <ul class="list-disc pl-6 text-sm">
                                    @foreach ($module->owns as $item)
                                        <li>{{ $item }}</li>
                                    @endforeach
                                </ul>
                                <x-field name="note" personal-note required maxlength="200" label="Why? (shown in the history)" :value="$failed ? old('note') : ''" :error="$failed ? $errors->first('note') : null" :old="false" />
                                <div><x-button variant="danger" size="sm">Switch {{ $lower }} off</x-button></div>
                            </form>
                        </details>
                    @else
                        <form method="POST" action="{{ route('core.modules.switch', $key, false) }}" @if ($failed) data-return-here @endif class="mt-3 flex flex-col gap-3 print:hidden">
                            @csrf
                            <input type="hidden" name="state" value="on">
                            <input type="hidden" name="module" value="{{ $key }}">
                            <x-field name="note" personal-note required maxlength="200" label="Why? (shown in the history)" :value="$failed ? old('note') : ''" :error="$failed ? $errors->first('note') : null" :old="false" />
                            <div><x-button size="sm">Switch {{ $lower }} on</x-button></div>
                        </form>
                    @endif
                @endcan
            </x-card>
        @endforeach
    </div>

    <x-section-heading>History</x-section-heading>
    @if ($history->isEmpty())
        <x-empty>No module has been switched yet.</x-empty>
    @else
        <x-table>
            <thead><tr><th>When</th><th>Module</th><th>Switched</th><th>By</th><th>Note</th></tr></thead>
            <tbody>
                @foreach ($history as $switch)
                    <tr>
                        <td>@datetime($switch->created_at)</td>
                        <td>{{ $modules[$switch->module]->name ?? $switch->module }}</td>
                        <td>{{ $switch->state }}</td>
                        <td>{{ $people[$switch->created_by]->name ?? 'Unknown' }}</td>
                        <td>{{ $switch->note }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <div class="mt-4">{{ $history->links() }}</div>
    @endif
@endsection
