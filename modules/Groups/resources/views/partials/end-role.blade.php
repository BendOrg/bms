{{-- Ending a role, or withdrawing one given by mistake (#368). Only a role with no last day can be ended; one that has one shows it. --}}
@if ($role->until_date !== null)
    <span class="text-muted">until {{ $role->until_date->format('j M Y') }}</span>
@else
{{-- :error="null": a refused date's error shows at the top of the page (#215). --}}
<x-form-row as="form" tight method="POST" action="{{ route('groups.roles.end', $role->id, false) }}">
    @csrf
    <x-field type="date" name="until" optional label="Last day" :error="null" :old="false" aria-label="Last day of {{ $role->contact->name }} as {{ $role->role->label() }}" />
    <x-button size="sm" variant="secondary">End role</x-button>
</x-form-row>
@endif
@include('groups::partials.withdraw', ['action' => route('groups.roles.withdraw', $role->id, false), 'what' => $role->contact->name.' as '.$role->role->label()])
