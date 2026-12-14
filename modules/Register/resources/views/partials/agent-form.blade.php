{{-- A small form to set or clear an agent. Needs $action, $field (the input name), $label and $value. With $date (a Y-m-d), a from-date field starts at that day. Shown to holders of edit-register, and to an owner for the tenant stays on their lot. --}}
<details class="mb-1 block text-left text-sm print:hidden">
    <summary class="cursor-pointer text-bend-teal underline">{{ $value ? 'Change the '.Str::lower($label) : 'Add a '.Str::lower($label) }}</summary>
    <form method="POST" action="{{ $action }}" class="mt-1 flex flex-wrap items-center gap-1">
        @csrf
        <x-input :name="$field" maxlength="500" :value="$value" :aria-label="$label" placeholder="Name and address" />
        @isset($date)
            <x-input type="date" name="applies_from" :value="$date" aria-label="Applies from" />
        @endisset
        <x-button variant="secondary" size="sm">Save</x-button>
    </form>
</details>
