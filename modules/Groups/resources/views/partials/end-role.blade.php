{{-- Ending a role, or withdrawing one given by mistake (#368). Only a role with no last day can be ended; one that has one shows it. --}}
@if ($role->until_date !== null)
    <span class="text-muted">until {{ $role->until_date->format('j M Y') }}</span>
@else
<x-dialog id="end-role-{{ $role->id }}" title="End {{ $role->contact->name }}’s role as {{ $role->role->label() }}" trigger="End role" button>
    <form method="POST" action="{{ route('groups.roles.end', $role->id, false) }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="end-role-{{ $role->id }}">
        <x-field type="date" name="until" optional label="Last day" help="Today if blank" full :returned="old('dialog') === 'end-role-'.$role->id" />
        <x-form-actions>
            <x-button size="sm">End role</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
@endif
{{-- Withdraw comes last in a row (#385): a row with more buttons passes 'withdraw' => false and adds it itself. --}}
@if ($withdraw ?? true)
@include('groups::partials.withdraw', ['action' => route('groups.roles.withdraw', $role->id, false), 'what' => $role->contact->name.' as '.$role->role->label()])
@endif
