{{-- Change an agency's own details in a pop-up. Needs $id (the dialog's id), $action (the URL the form posts
     to) and $agency. With $lot (a lot id), an officer's save comes back to that lot. A refused save comes
     back with old('dialog') naming this dialog: it opens again with the errors and what was typed. --}}
@php
    $lot ??= null;
    $reopen = old('dialog') === $id && $errors->any();
@endphp
<x-dialog :id="$id" :title="$agency->organisation_name" trigger="Edit details" button>
    <form method="POST" action="{{ $action }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="{{ $id }}">
        @if ($lot !== null)
            <input type="hidden" name="lot" value="{{ $lot }}">
        @endif
        <x-field label="Agency name" name="agency_name" required maxlength="120" :value="$agency->organisation_name" full :returned="$reopen" />
        <div class="flex flex-wrap gap-2">
            <x-field label="Contact first name" optional name="agency_first_name" maxlength="100" :value="$agency->first_name" :returned="$reopen" />
            <x-field label="Contact last name" optional name="agency_last_name" maxlength="100" :value="$agency->last_name" :returned="$reopen" />
        </div>
        <x-field label="Service address" name="agency_service_address" required maxlength="500" :value="$agency->address_for_service" full :returned="$reopen" />
        <div class="flex flex-wrap gap-2">
            <x-field label="Phone" optional name="agency_phone" maxlength="50" :value="$agency->phone" :returned="$reopen" />
            <x-field label="Email" optional type="email" name="agency_email" maxlength="255" :value="$agency->email" :returned="$reopen" />
        </div>
        <x-form-actions>
            <x-button size="sm">Save</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
