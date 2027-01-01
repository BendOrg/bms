{{-- Asks the person who did the work about a possible double (#452). `entry` has its worker loaded. --}}
@props(['entry', 'again' => false])
<x-dialog id="ask-entry-{{ $entry->id }}" title="Ask about the entry of {{ $entry->worker->name }}" :trigger="$again ? 'Ask again' : 'Ask about it'" button>
    <form method="POST" action="{{ route('wh.entries.ask', $entry->id, false) }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="ask-entry-{{ $entry->id }}">
        <x-field type="textarea" name="question" personal-note label="Your question" required maxlength="400" rows="3" full :returned="old('dialog') === 'ask-entry-'.$entry->id" />
        <x-help>They get it by email and on My hours, with your name. If they cannot log in, their carer gets it.</x-help>
        <x-form-actions>
            <x-button size="sm">Send the question</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
