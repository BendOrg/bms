{{-- A "Withdraw" button for a record entered by mistake: $action is the withdraw URL, $what names it in the pop-up's title. Groups' own copy of the register's, as Groups sits below the register. --}}
{{-- A pop-up behind a button, like every form a page repeats (#385). Its id comes from the withdraw URL, so each
     record's pop-up is its own, and a refused reason opens the same one again. --}}
<x-dialog id="withdraw-{{ substr(md5($action), 0, 12) }}" title="Withdraw {{ $what }}" trigger="Withdraw" button>
    <form method="POST" action="{{ $action }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="withdraw-{{ substr(md5($action), 0, 12) }}">
        <x-field name="reason" personal-note required maxlength="200" label="Reason" full :returned="old('dialog') === 'withdraw-'.substr(md5($action), 0, 12)" />
        <x-form-actions>
            <x-button variant="danger" size="sm">Withdraw</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
