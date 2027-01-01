{{-- One person's hours on a lot in a period, with the notes behind them. --}}
@props(['person', 'seesDecisions' => false])

<p>
    {{ $person->name }}
    <span class="text-muted tabular-nums">(@hours($person->done) of @hours($person->owed))</span>
    @foreach ($person->notes as $note)
        <span class="block text-xs text-muted">{{ ucfirst($seesDecisions ? $note->words() : $note->wordsWithoutDecision()) }}</span>
    @endforeach
</p>
