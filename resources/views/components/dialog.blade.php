{{-- A pop-up opened by a quiet link (or, with `button`, a small button). The form in the slot must send
     <input type="hidden" name="dialog" value="{id}">: a refused save then opens this pop-up again. --}}
@props(['id', 'title', 'trigger' => null, 'button' => false])
@php
    $reopen = old('dialog') === $id && $errors->any();
@endphp
<button type="button" data-dialog-open="{{ $id }}" @class([
    'print:hidden',
    'text-sm text-bend-teal underline hover:text-bend-teal-dark' => ! $button,
    'inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light' => $button,
])>{{ $trigger ?? $title }}</button>
<dialog id="{{ $id }}"{{ $reopen ? ' data-open-on-load' : '' }} aria-labelledby="{{ $id }}-title" class="m-auto w-full max-w-lg rounded-lg border border-bend-line bg-white p-5 text-left backdrop:bg-black/40">
    <h2 id="{{ $id }}-title" class="mb-3 text-lg font-semibold text-bend-teal-dark">{{ $title }}</h2>
    {{ $slot }}
</dialog>
