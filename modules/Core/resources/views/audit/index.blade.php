@extends('layouts.app')
@section('title', 'Audit trail')
@section('content')
    <x-page-heading>Audit trail</x-page-heading>
    <x-help class="mb-4">Every change in BMS is written here. BMS never changes or removes an entry; only a confirmed data removal blanks the removed person's details in it. Each entry carries a fingerprint made from its content and the fingerprint of the entry before it. Each time this page opens, BMS checks the entries written since the last check: that none is missing and that each still matches its fingerprint. Every night it checks the whole chain. This shows the trail hangs together, not who wrote it: someone with access to the database could rewrite an entry and every fingerprint after it.
        @if ($wholeCheck === null)
            No check of the whole chain has run yet.
        @elseif ($wholeCheck['intact'])
            The last check of the whole chain, on {{ $wholeCheck['at'] }}, found it intact.
        @else
            The last check of the whole chain, on {{ $wholeCheck['at'] }}, found it broken, so this page checks the whole chain each time it opens.
        @endif
        <a href="{{ route('core.audit.index', [], false) }}?check=whole" data-check-whole>Check the whole chain now</a></x-help>
    @if ($chain->intact)
        <p class="mb-4"><x-badge kind="signed" class="whitespace-normal break-all">{{ $line }}</x-badge></p>
    @else
        <p class="mb-4 rounded bg-error-surface px-3 py-2 text-sm font-medium text-error-ink">{{ $line }}</p>
    @endif
    @if ($wipes !== null)
        <p class="mb-4 rounded bg-error-surface px-3 py-2 text-sm font-medium text-error-ink" data-wipes-without-removal>{{ $wipes }}</p>
    @endif

    <x-card tone="amber" padding="sm" class="mb-4"><form method="GET" action="{{ route('core.audit.index', [], false) }}" class="flex flex-wrap items-end gap-3 text-sm">
        {{-- :error="null": A filter: nothing in it is refused, and another form's errors are not its own (#215). --}}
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
        <x-button :href="route('core.audit.csv', [], false).'?'.http_build_query(array_filter($filters, fn ($v) => $v !== ''))" variant="secondary" class="ml-auto">Download CSV</x-button>
    </form></x-card>

    <x-table label="Audit trail entries">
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
                <x-empty colspan="6">No entries match.</x-empty>
            @endforelse
        </tbody>
    </x-table>
    <div class="mt-4">{{ $entries->links() }}</div>
@endsection
