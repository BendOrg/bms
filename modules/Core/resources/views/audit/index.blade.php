@extends('layouts.app')
@section('title', 'Audit trail')
@section('content')
    <x-page-heading>Audit trail</x-page-heading>
    <p class="mb-4 text-sm text-bend-soft">Every change in BMS is written here and never altered. Each time this page opens, BMS checks the entries written since the last check.
        @if ($wholeCheck === null)
            No check of the whole chain has run yet.
        @elseif ($wholeCheck['intact'])
            The last check of the whole chain, on {{ $wholeCheck['at'] }}, found it intact.
        @else
            The last check of the whole chain, on {{ $wholeCheck['at'] }}, found it broken, so this page checks the whole chain each time it opens.
        @endif
        <a href="{{ route('core.audit.index', [], false) }}?check=whole" data-check-whole>Check the whole chain now</a></p>
    @if ($chain->intact)
        <p class="mb-4"><x-badge kind="signed" class="whitespace-normal break-all">{{ $line }}</x-badge></p>
    @else
        <p class="mb-4 rounded bg-red-50 px-3 py-2 text-sm font-medium text-red-800">{{ $line }}</p>
    @endif

    <x-card tone="amber" padding="sm" class="mb-4"><form method="GET" action="{{ route('core.audit.index', [], false) }}" class="flex flex-wrap items-end gap-3 text-sm">
        <x-field label="From" type="date" name="from" :value="$filters['from']" :error="null" :old="false" />
        <x-field label="To" type="date" name="to" :value="$filters['to']" :error="null" :old="false" />
        <x-field label="Module" type="select" name="module" :error="null">
                <option value="">All</option>
                @foreach ($modules as $module)
                    <option value="{{ $module }}" @selected($filters['module'] === $module)>{{ $module }}</option>
                @endforeach
            </x-field>
        <x-field label="Person" type="select" name="user" :error="null">
                <option value="">Anyone</option>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}" @selected($filters['user'] === (string) $person->id)>{{ $person->name }}</option>
                @endforeach
            </x-field>
        <x-field label="Words" type="search" name="q" :value="$filters['q']" :error="null" :old="false" />
        <x-button>Filter</x-button>
        <a href="{{ route('core.audit.index', [], false) }}" class="px-2 py-1">Clear</a>
        <a href="{{ route('core.audit.csv', [], false) }}?{{ http_build_query(array_filter($filters, fn ($v) => $v !== '')) }}" class="ml-auto rounded-lg border border-bend-teal px-3 py-1.5 font-semibold text-bend-teal no-underline hover:bg-bend-teal-light">Download CSV</a>
    </form></x-card>

    <x-table>
        <thead><tr><th>No.</th><th>When</th><th>Who</th><th>Module</th><th>Action</th><th>What</th></tr></thead>
        <tbody>
            @forelse ($entries as $entry)
                <tr data-entry="{{ $entry->seq }}">
                    <td>{{ $entry->seq }}</td>
                    <td class="whitespace-nowrap">{{ $entry->happened_at->format('Y-m-d H:i:s') }}</td>
                    @php($actor = $entry->actorShown() ?? $entry->current_name)
                    <td>{{ $actor ?? 'System' }}@if ($actor !== null && $entry->current_name !== null && $entry->current_name !== $actor) <span class="text-bend-soft">(now {{ $entry->current_name }})</span>@endif</td>
                    <td>{{ $entry->module }}</td>
                    <td>{{ $entry->action }}</td>
                    <td>
                        {{ $entry->text() }}
                        @php($before = $entry->beforeShown())
                        @php($after = $entry->afterShown())
                        @if ($before !== null || $after !== null)
                            <details class="mt-1 text-xs text-bend-soft">
                                <summary class="cursor-pointer">Before and after</summary>
                                @if ($before !== null)<div>Before: <code class="break-all">{{ json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</code></div>@endif
                                @if ($after !== null)<div>After: <code class="break-all">{{ json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</code></div>@endif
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
