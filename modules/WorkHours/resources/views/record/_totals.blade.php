{{-- The person's own hours and their household's, this period and the one before (#466). $totals: RecordTotals. --}}
<div class="mb-4 grid max-w-3xl gap-3 sm:grid-cols-2">
    @foreach ($totals as $total)
        <x-card :tone="$loop->first ? 'leaf' : 'teal'" padding="sm">
            <x-card-title>{{ $total['title'] }}</x-card-title>
            <x-help class="mb-1">{{ $total['period']->label() }}</x-help>
            <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1">
                <dt>Your hours</dt>
                <dd class="text-right tabular-nums"><b class="text-lg">@hours($total['done']) h</b>@if ($total['owed'] > 0) <span class="text-muted">of @hours($total['owed'])</span>@endif</dd>
                @foreach ($total['households'] as $household)
                    <dt>{{ count($total['households']) > 1 ? 'Household '.$household->label.', lot '.$household->lotNo : 'Your household' }}</dt>
                    <dd class="text-right tabular-nums"><b class="text-lg">@hours($household->done) h</b>@if ($household->owed > 0) <span class="text-muted">of @hours($household->owed)</span>@endif</dd>
                @endforeach
            </dl>
        </x-card>
    @endforeach
</div>
