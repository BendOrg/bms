@props(['periods', 'period', 'to', 'task' => null])
{{-- Another period's page: htmx loads it on a change; without scripting the Show button sends it. --}}
<form method="GET" action="{{ route('wh.periods.go', [], false) }}" class="mb-4 flex items-center gap-2"
    hx-get="{{ route('wh.periods.go', [], false) }}" hx-trigger="change" hx-target="#main" hx-select="#main" hx-swap="outerHTML" hx-push-url="true">
    <input type="hidden" name="to" value="{{ $to }}">
    @if ($task !== null)
        <input type="hidden" name="task" value="{{ $task }}">
    @endif
    <x-pill-select name="period" label="Period" tone="orange">
        @foreach ($periods as $choice)
            <option value="{{ $choice->key() }}" @selected($choice->key() === $period->key())>{{ $choice->label() }}</option>
        @endforeach
    </x-pill-select>
    <noscript><x-button variant="secondary" size="sm">Show</x-button></noscript>
</form>
