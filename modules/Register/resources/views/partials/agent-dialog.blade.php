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
<x-dialog :id="$id" :title="$title" :trigger="$trigger ?? null" :bag="$errorBag ?? 'default'" button>
    <form method="POST" action="{{ $action }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="{{ $id }}">
        @if ($unlisted)
            <x-help>Now: {{ $current->name }}. It is no longer on the list: choose an agency, or No agent.</x-help>
        @endif
        <x-field label="Agency" type="select" name="agency" :bag="$errorBag ?? 'default'" :returned="$reopen" full>
            @if ($unlisted)
                <option value="unlisted" @selected($chosen === 'unlisted')>Choose…</option>
            @endif
            <option value="">No agent</option>
            @foreach ($agencies as $agency)
                <option value="{{ $agency->id }}" @selected($chosen === (string) $agency->id)>{{ $agency->name }}</option>
            @endforeach
            <option value="new" @selected($chosen === 'new')>New agency…</option>
        </x-field>
        <x-fieldset legend="New agency">
            <x-help>Only for "New agency…" above.</x-help>
            <x-field label="Agency name" name="agency_name" maxlength="120" full :bag="$errorBag ?? 'default'" :returned="$reopen" />
            <div class="flex flex-wrap gap-2">
                <x-field label="Contact first name" optional name="agency_first_name" maxlength="100" :bag="$errorBag ?? 'default'" :returned="$reopen" />
                <x-field label="Contact last name" optional name="agency_last_name" maxlength="100" :bag="$errorBag ?? 'default'" :returned="$reopen" />
            </div>
            <x-field label="Service address" name="agency_service_address" maxlength="500" full :bag="$errorBag ?? 'default'" :returned="$reopen" />
            <div class="flex flex-wrap gap-2">
                <x-field label="Phone" optional name="agency_phone" maxlength="50" :bag="$errorBag ?? 'default'" :returned="$reopen" />
                <x-field label="Email" optional type="email" name="agency_email" maxlength="255" :bag="$errorBag ?? 'default'" :returned="$reopen" />
            </div>
        </x-fieldset>
        @if ($date !== null)
            <x-field label="Applies from" type="date" name="applies_from" required :value="$date" :bag="$errorBag ?? 'default'" :returned="$reopen" />
        @endif
        <x-form-actions>
            <x-button size="sm">Save</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
