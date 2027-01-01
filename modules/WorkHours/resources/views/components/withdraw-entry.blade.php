{{-- Withdraws an entry with a reason. `back`: the page to return to. `entry` has its worker loaded. --}}
@props(['entry', 'back'])
<x-dialog id="withdraw-entry-{{ $entry->id }}" title="Withdraw the entry of {{ $entry->worker->name }}" trigger="Withdraw" button>
    <form method="POST" action="{{ route('wh.entries.withdraw', $entry->id, false) }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="back" value="{{ $back }}">
        <input type="hidden" name="dialog" value="withdraw-entry-{{ $entry->id }}">
        <x-field name="reason" personal-note required maxlength="255" label="Why" full :returned="old('dialog') === 'withdraw-entry-'.$entry->id" />
        <x-help>The entry stays on My hours, struck through with this reason, and its hours no longer count. This cannot be undone.</x-help>
        <x-form-actions>
            <x-button size="sm">Withdraw</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
