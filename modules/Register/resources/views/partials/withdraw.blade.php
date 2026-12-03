{{-- A small "Withdraw (a mistake)" control: $action is the withdraw URL, $what names the entry for screen readers. --}}
<details class="inline-block text-left text-sm">
    <summary class="cursor-pointer text-bend-soft underline">Withdraw (a mistake)</summary>
    <form method="POST" action="{{ $action }}" class="mt-1 flex flex-wrap items-center gap-1">
        @csrf
        <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for withdrawing {{ $what }}" class="rounded-lg border border-bend-line bg-white px-2 py-1 text-sm">
        <x-button variant="danger" size="sm">Withdraw</x-button>
    </form>
</details>
