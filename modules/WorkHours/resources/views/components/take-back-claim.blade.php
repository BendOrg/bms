{{-- Takes a claim on a board job back (#462): its hours are withdrawn and the job is the claimer's again, to claim once more
     or give back. --}}
@props(['entry'])
<x-dialog id="take-back-{{ $entry->id }}" title="Take the claim back" trigger="Take the claim back" button>
    <form method="POST" action="{{ route('wh.entries.withdraw', $entry->id, false) }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="back" value="{{ route('wh.board.index', [], false) }}">
        <input type="hidden" name="dialog" value="take-back-{{ $entry->id }}">
        <x-field name="reason" personal-note required maxlength="255" label="Why" full :returned="old('dialog') === 'take-back-'.$entry->id" />
        <x-help>Wrong hours or date, or not finished after all? The hours come off, and the job is yours again to claim.</x-help>
        <x-form-actions>
            <x-button size="sm">Take it back</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
