{{-- Change an agency's own details in a pop-up. Needs $id (the dialog's id), $action (the URL the form posts
     to) and $agency. With $lot (a lot id), an officer's save comes back to that lot. A refused save comes
     back with old('dialog') naming this dialog: it opens again with the errors and what was typed. --}}
@php
    $lot ??= null;
    $reopen = old('dialog') === $id && $errors->any();
    $value = fn (string $field, ?string $saved) => $reopen ? old($field, $saved) : $saved;
@endphp
<button type="button" data-dialog-open="{{ $id }}" class="text-sm text-bend-teal underline print:hidden">Edit details</button>
<dialog id="{{ $id }}"{{ $reopen ? ' data-open-on-load' : '' }} aria-labelledby="{{ $id }}-title" class="m-auto w-full max-w-lg rounded-lg border border-bend-line bg-white p-5 text-left backdrop:bg-black/40">
    <h2 id="{{ $id }}-title" class="mb-3 text-lg font-semibold text-bend-teal-dark">{{ $agency->organisation_name }}</h2>
    <form method="POST" action="{{ $action }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="{{ $id }}">
        @if ($lot !== null)
            <input type="hidden" name="lot" value="{{ $lot }}">
        @endif
        <x-field label="Agency name" name="agency_name" required maxlength="120" :value="$value('agency_name', $agency->organisation_name)" :error="$reopen ? $errors->first('agency_name') : null" full :old="false" />
        <div class="flex flex-wrap gap-2">
            <x-field label="Contact first name" name="agency_first_name" maxlength="100" :value="$value('agency_first_name', $agency->first_name)" :error="$reopen ? $errors->first('agency_first_name') : null" :old="false" />
            <x-field label="Contact last name" name="agency_last_name" maxlength="100" :value="$value('agency_last_name', $agency->last_name)" :error="$reopen ? $errors->first('agency_last_name') : null" :old="false" />
        </div>
        <x-field label="Service address" name="agency_service_address" required maxlength="500" :value="$value('agency_service_address', $agency->address_for_service)" :error="$reopen ? $errors->first('agency_service_address') : null" full :old="false" />
        <div class="flex flex-wrap gap-2">
            <x-field label="Phone" name="agency_phone" maxlength="50" :value="$value('agency_phone', $agency->phone)" :error="$reopen ? $errors->first('agency_phone') : null" :old="false" />
            <x-field label="Email" type="email" name="agency_email" maxlength="255" :value="$value('agency_email', $agency->email)" :error="$reopen ? $errors->first('agency_email') : null" :old="false" />
        </div>
        <div class="flex gap-2">
            <x-button size="sm">Save</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </div>
    </form>
</dialog>
