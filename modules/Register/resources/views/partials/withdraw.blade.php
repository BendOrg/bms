{{-- A small "Withdraw (a mistake)" control: $action is the withdraw URL, $what names the entry for screen readers. --}}
<details data-print-closed class="inline-block text-left text-sm print:hidden">
    <summary class="cursor-pointer text-bend-soft underline">Withdraw (a mistake)</summary>
    <form method="POST" action="{{ $action }}" class="mt-1 flex flex-wrap items-end gap-1">
        @csrf
        <x-field name="reason" personal-note required maxlength="200" label="Reason" aria-label="Reason for withdrawing {{ $what }}" :error="null" :old="false" />
        <x-button variant="danger" size="sm">Withdraw</x-button>
    </form>
</details>
