{{-- A button by a membership to say since when it runs (#460): any day in the past. $membership; $group; $who: a name, or
     null for the user's own. $dialog: the pop-up's id, its own where a page shows one membership twice. --}}
<x-dialog :id="$dialog" :title="$who === null ? 'When did you join '.$group->label().'?' : 'When did '.$who.' join '.$group->label().'?'" trigger="Change start day" button>
    <form method="POST" action="{{ route('groups.memberships.start', $membership->id, false) }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="{{ $dialog }}">
        <x-field type="date" name="from" label="Member since" required full :value="old('dialog') === $dialog ? old('from') : $membership->from_date->toDateString()" :returned="old('dialog') === $dialog" />
        <x-help>Any day in the past, also from before BMS. If you don't know the exact day, pick one close to it.</x-help>
        <x-form-actions>
            <x-button size="sm">Save the start day</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
