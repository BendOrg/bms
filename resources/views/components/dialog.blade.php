{{-- A pop-up opened by a quiet link (or, with `button`, a small button). The form in the slot must send
     <input type="hidden" name="dialog" value="{id}">: a refused save then opens this pop-up again, with the errors its fields do not show at the top. `bag` names
     the error bag whose errors do that (default "default"). --}}
@props(['id', 'title', 'trigger' => null, 'button' => false, 'bag' => 'default'])
@php
    $reopen = old('dialog') === $id && isset($errors) && $errors->getBag($bag)->any();
    // A refusal that no field in the form shows would sit on the page behind the pop-up, where nobody sees it (#452).
    $unshown = $reopen ? collect($errors->getBag($bag)->all())->unique()->reject(fn (string $message): bool => str_contains((string) $slot, e($message))) : collect();
@endphp
@if ($button)
    <x-button type="button" variant="secondary" size="sm" data-dialog-open="{{ $id }}" class="print:hidden">{{ $trigger ?? $title }}</x-button>
@else
    <x-link data-dialog-open="{{ $id }}" class="text-sm print:hidden">{{ $trigger ?? $title }}</x-link>
@endif
<dialog id="{{ $id }}"{{ $reopen ? ' data-open-on-load' : '' }} aria-labelledby="{{ $id }}-title" class="m-auto w-full max-w-lg rounded-lg border border-border bg-surface p-5 text-left backdrop:bg-black/40">
    <x-card-title id="{{ $id }}-title" class="mb-3">{{ $title }}</x-card-title>
    @foreach ($unshown as $message)
        <p role="alert" class="mb-3 font-semibold text-danger">{{ $message }}</p>
    @endforeach
    {{ $slot }}
</dialog>
