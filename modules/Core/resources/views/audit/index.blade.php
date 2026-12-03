@extends('layouts.app')
@section('title', 'Audit trail')
@section('content')
    <h2 class="mb-2 text-xl font-semibold">Audit trail</h2>
    <p class="mb-4 text-sm text-slate-600">Every change in BMS is written here and never altered. The chain is checked each time this page opens.</p>
    @if ($chain->intact)
        <p class="mb-4 rounded bg-green-50 px-3 py-2 text-sm text-green-800 break-all">{{ $line }}</p>
    @else
        <p class="mb-4 rounded bg-red-50 px-3 py-2 text-sm font-medium text-red-800">{{ $line }}</p>
    @endif

    <form method="GET" action="/audit" class="mb-4 flex flex-wrap items-end gap-3 rounded border border-slate-200 bg-white p-3 text-sm">
        <label class="flex flex-col gap-1">From <input type="date" name="from" value="{{ $filters['from'] }}" class="rounded border border-slate-300 px-2 py-1"></label>
        <label class="flex flex-col gap-1">To <input type="date" name="to" value="{{ $filters['to'] }}" class="rounded border border-slate-300 px-2 py-1"></label>
        <label class="flex flex-col gap-1">Module
            <select name="module" class="rounded border border-slate-300 px-2 py-1">
                <option value="">All</option>
                @foreach ($modules as $module)
                    <option value="{{ $module }}" @selected($filters['module'] === $module)>{{ $module }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex flex-col gap-1">Person
            <select name="user" class="rounded border border-slate-300 px-2 py-1">
                <option value="">Anyone</option>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}" @selected($filters['user'] === (string) $person->id)>{{ $person->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex flex-col gap-1">Words <input type="search" name="q" value="{{ $filters['q'] }}" class="rounded border border-slate-300 px-2 py-1"></label>
        <button type="submit" class="rounded border border-slate-300 px-3 py-1">Filter</button>
        <a href="/audit" class="px-2 py-1 underline">Clear</a>
        <a href="/audit.csv?{{ http_build_query(array_filter($filters, fn ($v) => $v !== '')) }}" class="ml-auto rounded border border-slate-300 px-3 py-1">Download CSV</a>
    </form>

    <table class="w-full text-left text-sm">
        <thead class="bg-slate-100"><tr><th class="px-2 py-1">No.</th><th class="px-2 py-1">When</th><th class="px-2 py-1">Who</th><th class="px-2 py-1">Module</th><th class="px-2 py-1">Action</th><th class="px-2 py-1">What</th></tr></thead>
        <tbody>
            @forelse ($entries as $entry)
                <tr class="border-t border-slate-200 align-top" data-entry="{{ $entry->seq }}">
                    <td class="px-2 py-1">{{ $entry->seq }}</td>
                    <td class="px-2 py-1 whitespace-nowrap">{{ $entry->happened_at->format('Y-m-d H:i:s') }}</td>
                    <td class="px-2 py-1">{{ $entry->user_name ?? 'System' }}</td>
                    <td class="px-2 py-1">{{ $entry->module }}</td>
                    <td class="px-2 py-1">{{ $entry->action }}</td>
                    <td class="px-2 py-1">
                        {{ $entry->summary }}
                        @if ($entry->before_values !== null || $entry->after_values !== null)
                            <details class="mt-1 text-xs text-slate-600">
                                <summary class="cursor-pointer">Before and after</summary>
                                @if ($entry->before_values !== null)<div>Before: <code class="break-all">{{ json_encode($entry->before_values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</code></div>@endif
                                @if ($entry->after_values !== null)<div>After: <code class="break-all">{{ json_encode($entry->after_values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</code></div>@endif
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-2 py-3 text-slate-500">No entries match.</td></tr>
            @endforelse
        </tbody>
    </table>
    <div class="mt-4">{{ $entries->links() }}</div>
@endsection
