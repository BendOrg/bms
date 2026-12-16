{{-- Pick, add or clear an agent in a pop-up. Needs $id (the dialog's id), $title (the heading, and the link unless $trigger names it),
     $action (the URL the form posts to), $agencies (Agencies::list()) and $current (the agency now, or null).
     With $date (a Y-m-d), an "Applies from" field starts at that day. $errorBag names the error bag (default
     "default"). A refused save comes back with old('dialog') naming this dialog: it opens again with the
     errors and what was typed. A current agency off the list (withdrawn or awaiting removal) is named above
     the select, which then starts at a placeholder the server refuses, never at "No agent". --}}
@php
    $date ??= null;
    $bag = $errors->getBag($errorBag ?? 'default');
    $reopen = old('dialog') === $id && $bag->any();
    $value = fn (string $field, ?string $default = null) => $reopen ? old($field, $default) : $default;
    $unlisted = $current !== null && ! $agencies->contains('id', $current->id);
    $chosen = (string) $value('agency', $current === null ? '' : ($unlisted ? 'unlisted' : (string) $current->id));
@endphp
<button type="button" data-dialog-open="{{ $id }}" class="text-sm text-bend-teal underline hover:text-bend-teal-dark print:hidden">{{ $trigger ?? $title }}</button>
<dialog id="{{ $id }}"{{ $reopen ? ' data-open-on-load' : '' }} aria-labelledby="{{ $id }}-title" class="m-auto w-full max-w-lg rounded-lg border border-bend-line bg-white p-5 text-left backdrop:bg-black/40">
    <h2 id="{{ $id }}-title" class="mb-3 text-lg font-semibold text-bend-teal-dark">{{ $title }}</h2>
    <form method="POST" action="{{ $action }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="{{ $id }}">
        @if ($unlisted)
            <p class="text-sm text-bend-soft">Now: {{ $current->name }}. It is no longer on the list: choose an agency, or No agent.</p>
        @endif
        <x-field label="Agency" type="select" name="agency" :error="$reopen ? $bag->first('agency') : null" full>
            @if ($unlisted)
                <option value="unlisted" @selected($chosen === 'unlisted')>Choose…</option>
            @endif
            <option value="">No agent</option>
            @foreach ($agencies as $agency)
                <option value="{{ $agency->id }}" @selected($chosen === (string) $agency->id)>{{ $agency->name }}</option>
            @endforeach
            <option value="new" @selected($chosen === 'new')>New agency…</option>
        </x-field>
        <fieldset class="flex flex-col gap-2 rounded-lg border border-bend-line p-3">
            <legend class="px-1 text-sm font-semibold text-bend-teal-dark">New agency</legend>
            <p class="text-sm text-bend-soft">Only for "New agency…" above.</p>
            <x-field label="Agency name" name="agency_name" maxlength="120" :value="$value('agency_name')" :error="$reopen ? $bag->first('agency_name') : null" full :old="false" />
            <div class="flex flex-wrap gap-2">
                <x-field label="Contact first name" name="agency_first_name" maxlength="100" :value="$value('agency_first_name')" :error="$reopen ? $bag->first('agency_first_name') : null" :old="false" />
                <x-field label="Contact last name" name="agency_last_name" maxlength="100" :value="$value('agency_last_name')" :error="$reopen ? $bag->first('agency_last_name') : null" :old="false" />
            </div>
            <x-field label="Service address" name="agency_service_address" maxlength="500" :value="$value('agency_service_address')" :error="$reopen ? $bag->first('agency_service_address') : null" full :old="false" />
            <div class="flex flex-wrap gap-2">
                <x-field label="Phone" name="agency_phone" maxlength="50" :value="$value('agency_phone')" :error="$reopen ? $bag->first('agency_phone') : null" :old="false" />
                <x-field label="Email" type="email" name="agency_email" maxlength="255" :value="$value('agency_email')" :error="$reopen ? $bag->first('agency_email') : null" :old="false" />
            </div>
        </fieldset>
        @if ($date !== null)
            <x-field label="Applies from" type="date" name="applies_from" required :value="$value('applies_from', $date)" :error="$reopen ? $bag->first('applies_from') : null" :old="false" />
        @endif
        <div class="flex gap-2">
            <x-button size="sm">Save</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </div>
    </form>
</dialog>
