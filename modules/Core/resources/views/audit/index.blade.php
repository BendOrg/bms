@extends('layouts.app')
@section('title', 'Audit trail')
@section('content')
    <x-page-heading>Audit trail</x-page-heading>
    <p class="mb-4 text-sm text-bend-soft">Every change in BMS is written here and never altered. The chain is checked each time this page opens.</p>
    @if ($chain->intact)
        <p class="mb-4 rounded-lg border-l-4 border-bend-leaf bg-bend-leaf-light px-3.5 py-2.5 text-sm text-[#2F6B28] break-all">{{ $line }}</p>
    @else
        <p class="mb-4 rounded bg-red-50 px-3 py-2 text-sm font-medium text-red-800">{{ $line }}</p>
    @endif

    <x-card tone="amber" class="mb-4 p-3"><form method="GET" action="/audit" class="flex flex-wrap items-end gap-3 text-sm">
        <label class="flex flex-col gap-1">From <input type="date" name="from" value="{{ $filters['from'] }}" class="rounded-lg border border-bend-line px-2 py-1"></label>
        <label class="flex flex-col gap-1">To <input type="date" name="to" value="{{ $filters['to'] }}" class="rounded-lg border border-bend-line px-2 py-1"></label>
        <label class="flex flex-col gap-1">Module
            <select name="module" class="rounded-lg border border-bend-line px-2 py-1">
                <option value="">All</option>
                @foreach ($modules as $module)
                    <option value="{{ $module }}" @selected($filters['module'] === $module)>{{ $module }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex flex-col gap-1">Person
            <select name="user" class="rounded-lg border border-bend-line px-2 py-1">
                <option value="">Anyone</option>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}" @selected($filters['user'] === (string) $person->id)>{{ $person->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex flex-col gap-1">Words <input type="search" name="q" value="{{ $filters['q'] }}" class="rounded-lg border border-bend-line px-2 py-1"></label>
        <x-button variant="primary" class="px-3">Filter</x-button>
        <a href="/audit" class="px-2 py-1 text-bend-teal underline">Clear</a>
        <a href="/audit.csv?{{ http_build_query(array_filter($filters, fn ($v) => $v !== '')) }}" class="ml-auto rounded-lg border border-bend-teal px-3 py-1.5 font-semibold text-bend-teal no-underline hover:bg-bend-teal-light">Download CSV</a>
    </form></x-card>

    <x-table>
        <thead><tr><th>No.</th><th>When</th><th>Who</th><th>Module</th><th>Action</th><th>What</th></tr></thead>
        <tbody>
            @forelse ($entries as $entry)
                <tr data-entry="{{ $entry->seq }}">
                    <td>{{ $entry->seq }}</td>
                    <td class="whitespace-nowrap">{{ $entry->happened_at->format('Y-m-d H:i:s') }}</td>
                    <td>{{ $entry->user_name ?? 'System' }}</td>
                    <td>{{ $entry->module }}</td>
                    <td>{{ $entry->action }}</td>
                    <td>
                        {{ $entry->summary }}
                        @if ($entry->before_values !== null || $entry->after_values !== null)
                            <details class="mt-1 text-xs text-bend-soft">
                                <summary class="cursor-pointer">Before and after</summary>
                                @if ($entry->before_values !== null)<div>Before: <code class="break-all">{{ json_encode($entry->before_values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</code></div>@endif
                                @if ($entry->after_values !== null)<div>After: <code class="break-all">{{ json_encode($entry->after_values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</code></div>@endif
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-bend-soft">No entries match.</td></tr>
            @endforelse
        </tbody>
    </x-table>
    <div class="mt-4">{{ $entries->links() }}</div>
@endsection
