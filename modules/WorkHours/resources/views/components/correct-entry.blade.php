{{-- Corrects the day, hours or note of an entry (#452): the old entry is withdrawn and the right one recorded. `entry`
     has its worker loaded. --}}
@props(['entry'])
<x-dialog id="correct-entry-{{ $entry->id }}" title="Correct the entry of {{ $entry->worker->name }}" trigger="Correct it" button>
    <form method="POST" action="{{ route('wh.entries.correct', $entry->id, false) }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="correct-entry-{{ $entry->id }}">
        <div class="flex flex-wrap gap-3">
            <x-field type="date" name="work_date" label="Date" required :value="$entry->work_date->toDateString()" :returned="old('dialog') === 'correct-entry-'.$entry->id" />
            <x-field type="number" name="hours" label="Hours" required min="0.01" step="0.01" :value="$entry->hours" :returned="old('dialog') === 'correct-entry-'.$entry->id" />
        </div>
        <x-field name="note" personal-note label="Note (optional)" maxlength="255" full :value="$entry->note" :returned="old('dialog') === 'correct-entry-'.$entry->id" />
        <x-field name="reason" personal-note label="What was wrong" required maxlength="200" full :returned="old('dialog') === 'correct-entry-'.$entry->id" />
        <x-help>The old entry stays on the list, struck through, and this one takes its place. If the task is wrong, say that it is right and add which task it belongs to: an officer can move it.</x-help>
        <x-form-actions>
            <x-button size="sm">Save the correction</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
