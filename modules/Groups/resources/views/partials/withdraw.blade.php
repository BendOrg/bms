{{-- A small "Withdraw (a mistake)" control: $action is the withdraw URL, $what names the record for screen readers. Groups' own copy of the register's, as Groups sits below the register. --}}
<details data-print-closed class="inline-block text-left text-sm print:hidden">
    <summary class="cursor-pointer text-muted underline">Withdraw (a mistake)</summary>
    <form method="POST" action="{{ $action }}" class="mt-1 flex flex-wrap items-end gap-1">
        @csrf
        {{-- :error="null": several withdraw forms can sit on one page: a refused one's error shows at the top of the page (#215). --}}
        <x-field name="reason" personal-note required maxlength="200" label="Reason" aria-label="Reason for withdrawing {{ $what }}" :error="null" :old="false" />
        <x-button variant="danger" size="sm">Withdraw</x-button>
    </form>
</details>
