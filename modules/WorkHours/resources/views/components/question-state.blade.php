{{-- Where an officer's question about an entry stands (#452): waiting, answered, or the entry corrected. --}}
@props(['question', 'entry'])
@if ($question->answered_at === null)
    <x-badge kind="warn">In question</x-badge>
    <span class="block">{{ $question->askedBy->name }} asked @date($question->created_at): {{ $question->question }}</span>
@else
    <x-badge>{{ $question->replacement_entry_id === $entry->id ? 'Corrected' : 'Answered' }}</x-badge>
    <span class="block">{{ $question->answeredBy->name }} {{ $question->replacement_entry_id === $entry->id ? 'corrected it' : 'says it is right' }}, @date($question->answered_at){{ $question->answer === null ? '.' : ': '.$question->answer }}</span>
@endif
